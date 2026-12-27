<?php

/*
 * A target that accepts and then says nothing, for the reaper tests. Not a test
 * file.
 *
 *   php tests/Support/silent_target.php <pgsql|mysql>
 *
 * pgsql lets the login through (no TLS) and never answers a query; mysql never
 * sends the greeting, so the client hangs in the handshake. Output: the port it
 * listens on, on 127.0.0.1. It runs until it is killed, at most five minutes.
 */

$server = stream_socket_server('tcp://127.0.0.1:0');
$name = (string) stream_socket_get_name($server, false);

fwrite(STDOUT, substr($name, strrpos($name, ':') + 1)."\n");

$clients = [];
$deadline = time() + 300;

while (time() < $deadline) {
    $client = @stream_socket_accept($server, 5);

    if ($client === false) {
        continue;
    }

    // Kept, so the connection stays open.
    $clients[] = $client;

    if (($argv[1] ?? '') !== 'pgsql') {
        continue;
    }

    while (strlen($head = (string) fread($client, 8)) === 8) {
        ['length' => $length, 'code' => $code] = unpack('Nlength/Ncode', $head);

        // SSLRequest and GSSENCRequest: not offered.
        if ($length === 8 && in_array($code, [80877103, 80877104], true)) {
            fwrite($client, 'N');

            continue;
        }

        // The startup message: AuthenticationOk, ReadyForQuery, and then nothing ever again.
        if ($length > 8) {
            fread($client, $length - 8);
        }

        fwrite($client, 'R'.pack('NN', 8, 0).'Z'.pack('N', 5).'I');

        break;
    }
}
