<?php

/*
 * Runs the client against real vanilla Minecraft servers.
 *
 * Usage:
 *   php tests/RealServer/run.php --accept-eula [options] [version ...]
 *
 * For each version, the script downloads the server jar from Mojang, starts
 * the server on 127.0.0.1, runs the test cases, and stops the server. With no
 * version, it tests DEFAULT_VERSIONS. The version "latest" is the newest
 * release.
 *
 * Each test case compares the output of sendCommand() with the output of a
 * separate raw socket reader, and then sends "list" to make sure that the
 * connection still works.
 *
 * Options:
 *   --accept-eula          Accept the Minecraft EULA for the test servers
 *                          (https://aka.ms/MinecraftEULA). Required.
 *   --java=<path>          The Java binary. Default: java on the PATH.
 *   --java=<major>:<path>  The Java binary for server versions that need Java
 *                          <major> or older. Give it once for each Java version.
 *   --iterations=<n>       The number of runs of each test case. Default: 5.
 *   --dir=<path>           The folder for the server jars and worlds. Default:
 *                          minecraft-rcon-real-server in the temp folder.
 *   --port=<port>          The RCON port. The game port is <port> + 1.
 *                          Default: 25598.
 *
 * Example:
 *   php tests/RealServer/run.php --accept-eula --java=21:/opt/jdk-21/bin/java --java=25:/opt/jdk-25/bin/java 1.12.2 latest
 *
 * The exit code is 1 when a test case fails or a server does not start.
 */

use Stilling\MinecraftRcon\Rcon;

require_once __DIR__ . "/../../vendor/autoload.php";

const DEFAULT_VERSIONS = [
	"1.6.4", "1.7.10", "1.8.9", "1.9.4", "1.12.2", "1.13.2", "1.14.4", "1.15.2",
	"1.16.5", "1.17.1", "1.18.2", "1.19.4", "1.20.6", "1.21.11", "26.1.2", "26.4",
];
const MANIFEST_URL = "https://piston-meta.mojang.com/mc/game/version_manifest_v2.json";
const HOST = "127.0.0.1";
const PASSWORD = "real-server-test";

function fetch(string $url): string {
	$context = stream_context_create(["http" => ["user_agent" => "minecraft-rcon-real-server-test", "timeout" => 120]]);
	$data = @file_get_contents($url, false, $context);

	if ($data === false) {
		throw new RuntimeException("Cannot download $url");
	}

	return $data;
}

function portIsOpen(int $port): bool {
	$socket = @fsockopen(HOST, $port, $errorCode, $errorMessage, 0.2);

	if ($socket === false) {
		return false;
	}

	fclose($socket);
	return true;
}

/*
 * Raw RCON access that does not use the client under test.
 */

function rawPacket(int $id, int $type, string $body): string {
	$packet = pack("VV", $id, $type) . $body . "\x00\x00";

	return pack("V", strlen($packet)) . $packet;
}

/**
 * @param resource $socket
 */
function rawRead($socket, int $length): ?string {
	$data = "";

	while (strlen($data) < $length) {
		$chunk = @fread($socket, $length - strlen($data));

		if ($chunk === false || $chunk === "") {
			return null;
		}

		$data .= $chunk;
	}

	return $data;
}

/**
 * @param resource $socket
 * @return array{id: int, size: int, body: string}|null
 */
function rawReadPacket($socket): ?array {
	$header = rawRead($socket, 4);

	if ($header === null) {
		return null;
	}

	$size = unpack("V", $header)[1];
	$packet = rawRead($socket, $size);

	if ($packet === null) {
		return null;
	}

	return ["id" => unpack("V", substr($packet, 0, 4))[1], "size" => $size, "body" => substr($packet, 8, -2)];
}

/**
 * Connects and authenticates. Minecraft 1.15 and older start the thread of a
 * new RCON connection before they mark it as running, and the thread closes
 * the connection when it sees that it is not running. On a busy machine this
 * happens now and then, so a connection that closes before the
 * authentication reply is tried again.
 *
 * @return resource
 */
function rawConnect(int $port) {
	for ($attempt = 1; $attempt <= 5; $attempt++) {
		$socket = @fsockopen(HOST, $port, $errorCode, $errorMessage, 3);

		if ($socket === false) {
			throw new RuntimeException("Cannot connect to the server: $errorMessage");
		}

		stream_set_timeout($socket, 3);
		@fwrite($socket, rawPacket(1, 3, PASSWORD));

		if (rawReadPacket($socket) !== null) {
			return $socket;
		}

		fclose($socket);
		echo "The server closed a new connection before the authentication reply. Trying again.\n";
	}

	throw new RuntimeException("The server closed 5 new connections before the authentication reply");
}

/**
 * Sends the command alone, waits up to 10 seconds for the first packet, and
 * then reads packets until the connection is idle for 0.7 seconds.
 *
 * @return array{output: string, sizes: list<int>}
 */
function reference(int $port, string $command): array {
	$socket = rawConnect($port);
	fwrite($socket, rawPacket(2, 2, $command));
	stream_set_timeout($socket, 10);

	$output = "";
	$sizes = [];

	while (($packet = rawReadPacket($socket)) !== null) {
		if ($packet["id"] === 2) {
			$output .= $packet["body"];
			$sizes[] = $packet["size"];
		}

		stream_set_timeout($socket, 0, 700_000);
	}

	fclose($socket);

	return ["output" => $output, "sizes" => $sizes];
}

/**
 * Sends each command on its own and waits for its answer.
 *
 * @param list<string> $commands
 */
function runSetup(int $port, array $commands): void {
	$socket = rawConnect($port);

	foreach ($commands as $index => $command) {
		fwrite($socket, rawPacket($index + 2, 2, $command));

		if (rawReadPacket($socket) === null) {
			throw new RuntimeException("No answer to the setup command: " . substr($command, 0, 60));
		}
	}

	fclose($socket);
}

/*
 * Test cases. Each case prepares the world and returns the command to test.
 */

/**
 * Fills a storage list so that "data get storage" gives about $target bytes
 * of output. For ASCII text the size is exact.
 */
function storageCase(int $port, int $target, string $unit): string {
	$build = static function (int $full, int $last) use ($unit): array {
		$commands = ["data modify storage rcon:test v set value []"];

		for ($i = 0; $i < $full; $i++) {
			$commands[] = "data modify storage rcon:test v append value \"" . str_repeat($unit, intdiv(1000, strlen($unit))) . "\"";
		}

		$commands[] = "data modify storage rcon:test v append value \"" . str_repeat($unit, $last) . "\"";

		return $commands;
	};

	$full = intdiv($target, 1004);
	runSetup($port, $build($full, 10));
	$base = strlen(reference($port, "data get storage rcon:test v")["output"]);
	runSetup($port, $build($full, max(0, 10 + intdiv($target - $base, strlen($unit)))));

	return "data get storage rcon:test v";
}

/**
 * Adds scoreboard objectives and lists all of them. Minecraft 1.12 and older
 * take the display name as plain text, newer versions as a text component.
 */
function scoreboardCase(int $port, string $profile, string $prefix, int $count, string $display): string {
	$commands = [];

	for ($i = 0; $i < $count; $i++) {
		$commands[] = $profile === "legacy"
			? "scoreboard objectives add $prefix$i dummy $display"
			: "scoreboard objectives add $prefix$i dummy \"$display\"";
	}

	runSetup($port, $commands);

	return "scoreboard objectives list";
}

/**
 * @return array<string, Closure(): string>
 */
function testCases(int $port, string $profile): array {
	$cases = [
		"list" => static fn (): string => "list",
		"help" => static fn (): string => "help",
	];

	if ($profile === "storage") {
		foreach ([3999, 4095, 4096, 4097, 8192, 8193, 13000] as $bytes) {
			$cases["storage, $bytes bytes"] = static fn (): string => storageCase($port, $bytes, "a");
		}

		$cases["storage, 2-byte characters"] = static fn (): string => storageCase($port, 9000, "ø");
		$cases["storage, 3-byte characters"] = static fn (): string => storageCase($port, 13000, "€");
		$cases["storage, 4-byte characters"] = static fn (): string => storageCase($port, 13000, "😀");
	}

	$cases["scoreboard, ASCII"] = static fn (): string => scoreboardCase($port, $profile, "a", 150, str_repeat("abcdefgh", 4));
	$cases["scoreboard, 2-byte characters"] = static fn (): string => scoreboardCase($port, $profile, "b", 150, str_repeat("ø", 32));
	$cases["scoreboard, 3-byte characters"] = static fn (): string => scoreboardCase($port, $profile, "c", 100, str_repeat("€", 32));

	return $cases;
}

/**
 * @return int The number of failed runs.
 */
function runCases(int $port, string $profile, int $iterations): int {
	$failures = 0;

	foreach (testCases($port, $profile) as $name => $makeCommand) {
		$command = $makeCommand();
		$expected = reference($port, $command);
		$rcon = new Rcon(HOST, $port, PASSWORD, 3);
		$failed = 0;
		$note = "";

		for ($i = 0; $i < $iterations; $i++) {
			$step = "connect";

			try {
				if (!$rcon->isConnected()) {
					$rcon->disconnect();
					$rcon->connect();
				}

				$step = "command";
				$output = $rcon->sendCommand($command);
				$step = "list";
				$next = $rcon->sendCommand("list");

				if ($output !== $expected["output"]) {
					$failed++;
					$note = sprintf("got %d bytes, expected %d bytes", strlen($output), strlen($expected["output"]));
				} elseif (!str_starts_with($next, "There are ")) {
					$failed++;
					$note = "the next command returned \"" . substr($next, 0, 40) . "\"";
				}
			} catch (Throwable $e) {
				$failed++;
				$note = "$step: " . get_class($e) . ": " . $e->getMessage();
				$rcon->disconnect();
			}
		}

		$rcon->disconnect();
		$failures += $failed;

		printf(
			"%-9s %-30s %6d bytes in %d packet(s), largest %5d bytes%s\n",
			$failed === 0 ? "OK" : "FAIL $failed/$iterations",
			$name,
			strlen($expected["output"]),
			count($expected["sizes"]),
			$expected["sizes"] === [] ? 0 : max($expected["sizes"]),
			$failed === 0 ? "" : "  $note",
		);
	}

	return $failures;
}

/*
 * Servers.
 */

/**
 * @return array{0: int, 1: int}
 */
function versionNumbers(string $version): array {
	$parts = array_map("intval", explode(".", $version));

	return [$parts[0], $parts[1] ?? 0];
}

/**
 * "storage" for 1.15 and newer, "brigadier" for 1.13 and 1.14, "legacy" for
 * 1.12 and older.
 */
function profileFor(string $version): string {
	[$major, $minor] = versionNumbers($version);

	if ($major > 1 || $minor >= 15) {
		return "storage";
	}

	return $minor >= 13 ? "brigadier" : "legacy";
}

function levelTypeFor(string $version): string {
	[$major, $minor] = versionNumbers($version);

	return $major > 1 || $minor >= 19 ? "minecraft\\:flat" : "FLAT";
}

/**
 * @param array<int, string> $javaByMajor
 */
function pickJava(array $javaByMajor, string $defaultJava, int $required): string {
	ksort($javaByMajor);

	foreach ($javaByMajor as $major => $path) {
		if ($major >= $required) {
			return $path;
		}
	}

	return $defaultJava;
}

/**
 * @param array{url: string, sha1: string} $server
 */
function prepareServer(string $dir, array $server, int $port, string $levelType): void {
	if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
		throw new RuntimeException("Cannot create $dir");
	}

	$jar = $dir . DIRECTORY_SEPARATOR . "server.jar";

	if (!is_file($jar) || sha1_file($jar) !== $server["sha1"]) {
		$data = fetch($server["url"]);

		if (sha1($data) !== $server["sha1"]) {
			throw new RuntimeException("The downloaded server jar does not match its SHA-1");
		}

		file_put_contents($jar, $data);
	}

	file_put_contents($dir . DIRECTORY_SEPARATOR . "eula.txt", "eula=true\n");
	file_put_contents($dir . DIRECTORY_SEPARATOR . "server.properties", implode("\n", [
		"server-ip=" . HOST,
		"server-port=" . ($port + 1),
		"enable-rcon=true",
		"rcon.port=$port",
		"rcon.password=" . PASSWORD,
		"online-mode=false",
		"level-type=$levelType",
		"generate-structures=false",
		"spawn-protection=0",
		"max-players=2",
		"motd=rcon test",
	]) . "\n");
}

/**
 * Starts the server and waits until RCON is ready.
 *
 * @return array{0: resource, 1: array<int, resource>}
 */
function startServer(string $java, string $dir): array {
	$log = $dir . DIRECTORY_SEPARATOR . "server.log";
	$process = proc_open(
		[$java, "-Xmx2G", "-jar", "server.jar", "nogui"],
		[0 => ["pipe", "r"], 1 => ["file", $log, "w"], 2 => ["redirect", 1]],
		$pipes,
		$dir,
	);

	if ($process === false) {
		throw new RuntimeException("Cannot start $java");
	}

	$deadline = microtime(true) + 240;

	while (microtime(true) < $deadline && proc_get_status($process)["running"]) {
		if (str_contains((string) @file_get_contents($log), "RCON running")) {
			sleep(2);
			return [$process, $pipes];
		}

		usleep(500_000);
	}

	stopServer($process, $pipes);
	$lastLines = array_slice(file($log) ?: [], -15);

	throw new RuntimeException("The server did not start RCON. The last lines of $log:\n" . implode("", $lastLines));
}

/**
 * Sends "stop" to the server console, and ends the process if the server
 * does not stop within 90 seconds.
 *
 * @param resource $process
 * @param array<int, resource> $pipes
 */
function stopServer($process, array $pipes): void {
	if (proc_get_status($process)["running"]) {
		@fwrite($pipes[0], "stop\n");
		@fflush($pipes[0]);
		$deadline = microtime(true) + 90;

		while (microtime(true) < $deadline && proc_get_status($process)["running"]) {
			usleep(500_000);
		}

		if (proc_get_status($process)["running"]) {
			proc_terminate($process);
		}
	}

	@fclose($pipes[0]);
	proc_close($process);
}

/*
 * Main.
 */

$options = getopt("", ["accept-eula", "java:", "iterations:", "dir:", "port:"], $restIndex);

if (!isset($options["accept-eula"])) {
	fwrite(STDERR, "The test servers need the Minecraft EULA (https://aka.ms/MinecraftEULA). Add --accept-eula to accept it.\n");
	exit(2);
}

$defaultJava = "java";
$javaByMajor = [];

foreach ((array) ($options["java"] ?? []) as $value) {
	if (preg_match('/^(\d+):(.+)$/', (string) $value, $matches) === 1) {
		$javaByMajor[(int) $matches[1]] = $matches[2];
	} else {
		$defaultJava = (string) $value;
	}
}

$iterations = max(1, (int) ($options["iterations"] ?? 5));
$workDir = (string) ($options["dir"] ?? sys_get_temp_dir() . DIRECTORY_SEPARATOR . "minecraft-rcon-real-server");
$port = (int) ($options["port"] ?? 25598);
$versions = array_slice($argv, $restIndex) ?: DEFAULT_VERSIONS;

$manifest = json_decode(fetch(MANIFEST_URL), true);
$versionUrls = array_column($manifest["versions"], "url", "id");
$summary = [];
$exitCode = 0;

foreach ($versions as $version) {
	if ($version === "latest") {
		$version = $manifest["latest"]["release"];
	}

	echo "== $version\n";

	if (portIsOpen($port) || portIsOpen($port + 1)) {
		fwrite(STDERR, "Port $port or " . ($port + 1) . " is in use. Stop the program that uses it, or use --port.\n");
		exit(2);
	}

	try {
		if (!isset($versionUrls[$version])) {
			throw new RuntimeException("Mojang does not list the version $version");
		}

		$versionJson = json_decode(fetch($versionUrls[$version]), true);
		$server = $versionJson["downloads"]["server"] ?? null;

		if ($server === null) {
			throw new RuntimeException("Mojang has no server jar for $version");
		}

		$required = (int) ($versionJson["javaVersion"]["majorVersion"] ?? 8);
		$java = pickJava($javaByMajor, $defaultJava, $required);
		$profile = profileFor($version);
		$dir = $workDir . DIRECTORY_SEPARATOR . $version;

		prepareServer($dir, $server, $port, levelTypeFor($version));
		echo "Java: $java (the server needs Java $required or newer), profile: $profile\n";

		[$process, $pipes] = startServer($java, $dir);

		try {
			$failures = runCases($port, $profile, $iterations);
		} finally {
			stopServer($process, $pipes);
		}

		$summary[$version] = $failures === 0 ? "OK" : "$failures failed run(s)";

		if ($failures > 0) {
			$exitCode = 1;
		}
	} catch (Throwable $e) {
		echo get_class($e) . ": " . $e->getMessage() . "\n";
		$summary[$version] = "error: " . strtok($e->getMessage(), "\n");
		$exitCode = 1;
	}
}

echo "\n== Summary\n";

foreach ($summary as $version => $result) {
	printf("%-9s %s\n", $version, $result);
}

exit($exitCode);
