<?php namespace Tests\FakeServer;

use Stilling\MinecraftRcon\Rcon;

class FakeServer {
	protected mixed $server;
	protected bool $shouldStop = false;
	protected bool $shouldClose = false;

	public function __construct(
		protected string $host = "127.0.0.1",
		protected int $port = 25575,
		protected string $password = "1234",
	) {}

	public function listen(): void {
		$this->server = stream_socket_server("tcp://{$this->host}:{$this->port}", $errno, $errstr);

		if (!$this->server) {
			fwrite(STDERR, "Error: $errstr ($errno)\n");
			exit(1);
		}

		echo "Fake RCON server listening on {$this->host}:{$this->port}\n";

		while ($conn = @stream_socket_accept($this->server, -1)) {
			echo "Client connected\n";

			while (!feof($conn)) {
				// Like Minecraft, read each request with one read of up to 1460
				// bytes, and close the connection when that read does not hold
				// exactly one packet.
				$data = fread($conn, 1460);
				if ($data === false || strlen($data) < 4) break;

				$size = unpack('Vsize', $data)['size'];

				if ($size !== strlen($data) - 4) {
					echo "Read of " . strlen($data) . " bytes does not hold exactly one packet, closing connection\n";
					break;
				}

				$req = unpack('V1id/V1type/a*body', substr($data, 4));

				if (!is_array($req)) {
					throw new \Exception("Failed to unpack packet");
				}

				$req["body"] = rtrim($req["body"], "\x00");

				echo "Received packet id={$req['id']} type={$req['type']} body={$req['body']}\n";

				if ($req["type"] === Rcon::PACKET_TYPE_AUTH) {
					$this->handleAuth($conn, $req);;
				} elseif ($req["type"] === Rcon::PACKET_TYPE_EXEC_CMD) {
					$this->handleExecCmd($conn, $req);
				} else {
					echo "Unknown packet type {$req['type']}\n";
				}

				if ($this->shouldClose) {
					break;
				}
			}

			fclose($conn);
			$this->shouldClose = false;

			if ($this->shouldStop) {
				echo "Stopping server...\n";
				fclose($this->server);
				exit(0);
			}
		}

		fclose($this->server);
	}

	protected function handleAuth($conn, array $req): void {
		$isOk = $req["body"] === $this->password ? "OK" : "FAIL";
		echo "Auth request using {$req['body']} $isOk\n";

		$this->sendResponse(
			$conn,
			$req["body"] === $this->password
				? $req["id"]
				: 4294967295,
			Rcon::PACKET_TYPE_AUTH_RESPONSE,
		);
	}

	protected function handleExecCmd($conn, array $req): void {
		if ($req["body"] === "stop") {
			$this->shouldStop = true;
			$this->sendResponse($conn, $req["id"], Rcon::PACKET_TYPE_RESPONSE_VALUE, "Server stopped");
			return;
		}

		if ($req["body"] === "disconnect") {
			$this->shouldClose = true;
			return;
		}

		if (str_starts_with($req["body"], "invalid-size ")) {
			$size = (int) substr($req["body"], strlen("invalid-size "));
			fwrite($conn, pack('V', $size));
			return;
		}

		if (str_starts_with($req["body"], "force-timeout ")) {
			$delay = (int) substr($req["body"], strlen("force-timeout "));
			sleep($delay);
			$this->sendResponse($conn, $req["id"], Rcon::PACKET_TYPE_RESPONSE_VALUE);
			return;
		}

		if (str_starts_with($req["body"], "echo ")) {
			$this->sendResponse($conn, $req["id"], Rcon::PACKET_TYPE_RESPONSE_VALUE, substr($req["body"], 5));
			return;
		}

		if (preg_match('/^repeat (\d+) (.+)$/s', $req["body"], $matches) === 1) {
			$this->sendResponse($conn, $req["id"], Rcon::PACKET_TYPE_RESPONSE_VALUE, str_repeat($matches[2], (int) $matches[1]));
			return;
		}

		$this->sendResponse($conn, $req["id"], Rcon::PACKET_TYPE_RESPONSE_VALUE, "Unknown command: {$req["body"]}");
	}

	protected function sendResponse($conn, int $reqId, int $type, string $body = ""): void {
		// Like Minecraft, split the body into parts of at most 4096 characters
		$chunks = mb_str_split($body, 4096);

		if (count($chunks) === 0) {
			$chunks[] = "";
		}

		$chunkCount = count($chunks);

		echo "Response chunk count: $chunkCount\n";

		foreach ($chunks as $chunk) {
			// RCON body is null-terminated
			$responseBody = $chunk . "\x00\x00";
			// id + type + body
			$responseSize = 4 + 4 + strlen($responseBody);

			$packet  = pack('V', $responseSize);
			$packet .= pack('V', $reqId);
			$packet .= pack('V', $type);
			$packet .= $responseBody;

			fwrite($conn, $packet);
		}
	}
}
