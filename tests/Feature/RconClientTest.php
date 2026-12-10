<?php

use Stilling\MinecraftRcon\Exceptions\AuthException;
use Stilling\MinecraftRcon\Exceptions\ConnectionException;
use Stilling\MinecraftRcon\Exceptions\PacketException;
use Stilling\MinecraftRcon\Exceptions\TimeoutException;
use Stilling\MinecraftRcon\Rcon;

test("single packet response", function () {
	$rcon = new Rcon(
		"127.0.0.1",
		25575,
		"1234",
		1,
	);
	$rcon->connect();

	expect($rcon->sendCommand("echo hello"))->toEqual("hello");

	$rcon->disconnect();
});

test("multi packet response", function (string $text, int $count) {
	$rcon = new Rcon(
		"127.0.0.1",
		25575,
		"1234",
		1,
	);
	$rcon->connect();

	expect($rcon->sendCommand("repeat $count $text"))->toEqual(str_repeat($text, $count));
	expect($rcon->sendCommand("echo next"))->toEqual("next");

	$rcon->disconnect();
})->with([
	"4096 characters in one packet" => ["a", 4096],
	"4097 characters in two packets" => ["a", 4097],
	"10000 characters in three packets" => ["a", 10000],
	"two-byte characters" => ["ø", 10000],
	"three-byte characters" => ["€", 10000],
]);

test("sends many commands in a row", function () {
	$rcon = new Rcon(
		"127.0.0.1",
		25575,
		"1234",
		1,
	);
	$rcon->connect();

	for ($i = 0; $i < 50; $i++) {
		expect($rcon->sendCommand("echo $i"))->toEqual((string) $i);
	}

	$rcon->disconnect();
});

test("allows disconnecting and reconnecting", function () {
	$rcon = new Rcon(
		"127.0.0.1",
		25575,
		"1234",
		1,
	);
	$rcon->connect();
	$rcon->disconnect();
	$rcon->connect();

	expect($rcon->sendCommand("echo hello"))->toEqual("hello");

	$rcon->disconnect();
});

test("reports connection state", function () {
	$rcon = new Rcon(
		"127.0.0.1",
		25575,
		"1234",
		1,
	);
	expect($rcon->isConnected())->toBeFalse();

	$rcon->connect();
	expect($rcon->isConnected())->toBeTrue();

	$rcon->disconnect();
	expect($rcon->isConnected())->toBeFalse();
});

test("throws if sending command before connecting", function () {
	$rcon = new Rcon(
		"127.0.0.1",
		25575,
		"1234",
		1,
	);
	expect(fn () => $rcon->sendCommand("echo hello"))->toThrow(ConnectionException::class, "Not connected");
});

test("throws if already connected", function () {
	$rcon = new Rcon(
		"127.0.0.1",
		25575,
		"1234",
		1,
	);
	$rcon->connect();

	expect(fn () => $rcon->connect())->toThrow(ConnectionException::class, "Already connected");
});

test("throws if cant connect", function () {
	$rcon = new Rcon(
		"127.0.0.2",
		25576,
		"1234",
		1,
	);
	expect(fn () => $rcon->connect())->toThrow(ConnectionException::class);
});

test("throws if password is incorrect", function () {
	$rcon = new Rcon(
		"127.0.0.1",
		25575,
		"12345",
		1,
	);
	expect(fn () => $rcon->connect())->toThrow(AuthException::class, "Failed to authorize");;
});

test("throws when command exceeds max packet size", function () {
	$rcon = new Rcon(
		"127.0.0.1",
		25575,
		"1234",
		1,
	);
	$rcon->connect();

	// 1446 bytes is the largest command body that fits the 1460-byte packet.
	$atLimit = str_repeat("a", 1446 - strlen("echo "));
	expect($rcon->sendCommand("echo " . $atLimit))->toEqual($atLimit);

	$overLimit = str_repeat("a", 1447 - strlen("echo "));
	expect(fn () => $rcon->sendCommand("echo " . $overLimit))->toThrow(PacketException::class);

	$rcon->disconnect();
});

test("throws on timeout", function () {
	$rcon = new Rcon(
		"127.0.0.1",
		25575,
		"1234",
		$timeout = 1,
	);
	$rcon->connect();

	expect(fn () => $rcon->sendCommand("force-timeout $timeout"))->toThrow(TimeoutException::class);;
});

test("throws and disconnects when the server closes the connection", function () {
	$rcon = new Rcon(
		"127.0.0.1",
		25575,
		"1234",
		1,
	);
	$rcon->connect();

	expect(fn () => $rcon->sendCommand("disconnect"))->toThrow(ConnectionException::class, "Connection closed while reading");
	expect($rcon->isConnected())->toBeFalse();
});

test("throws and disconnects on an invalid response packet size", function (int $size) {
	$rcon = new Rcon(
		"127.0.0.1",
		25575,
		"1234",
		1,
	);
	$rcon->connect();

	expect(fn () => $rcon->sendCommand("invalid-size $size"))->toThrow(PacketException::class, "Invalid response packet size of $size bytes");
	expect($rcon->isConnected())->toBeFalse();
})->with([9, 12299]);

test("stop", function () {
	$rcon = new Rcon(
		"127.0.0.1",
		25575,
		"1234",
		1,
	);
	$rcon->connect();

	expect($rcon->sendCommand("stop"))->toEqual("Server stopped");

	$rcon->disconnect();
});
