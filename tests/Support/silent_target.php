<?php

/*
 * A target that stops answering, for the reaper and frozen target tests. Not a
 * test file.
 *
 *   php tests/Support/silent_target.php <pgsql|mysql>
 *   php tests/Support/silent_target.php proxy <host> <port> <marker> [server]
 *
 * pgsql lets the login through (no TLS) and never answers a query; mysql never
 * sends the greeting, so the client hangs in the handshake. proxy stands in
 * front of a real server and relays (no TLS) until a client sends a message
 * that holds <marker>: the server still gets that message, and from then on
 * nothing is relayed in either direction, for the old connections and for new
 * ones, as if the server had frozen. With "server" the marker is awaited in what
 * the server sends instead: the piece that holds it still reaches the client, so
 * the silence falls in the middle of an answer. Output: the port it listens on, on
 * 127.0.0.1. It runs until it is killed, at most five minutes.
 */

$server = stream_socket_server('tcp://127.0.0.1:0');
$name = (string) stream_socket_get_name($server, false);

fwrite(STDOUT, substr($name, strrpos($name, ':') + 1)."\n");

$clients = [];
$deadline = time() + 300;

if (($argv[1] ?? '') === 'proxy') {
    [, , $host, $port, $marker] = $argv;
    $fromServer = ($argv[5] ?? '') === 'server';

    // Stream id => [the socket, the one its bytes go to, whether it is the client's side].
    $routes = [];
    $frozen = false;

    while (time() < $deadline) {
        $read = [$server, ...($frozen ? [] : array_column($routes, 0))];
        $write = $except = null;

        if (stream_select($read, $write, $except, 1) < 1) {
            continue;
        }

        foreach ($read as $socket) {
            if ($socket === $server) {
                $client = stream_socket_accept($server, 5);
                // Kept either way, so the connection stays open.
                $clients[] = $client;

                if (! $frozen) {
                    $upstream = stream_socket_client("tcp://{$host}:{$port}");
                    $routes[(int) $client] = [$client, $upstream, true];
                    $routes[(int) $upstream] = [$upstream, $client, false];
                }

                continue;
            }

            // Closed by an earlier turn of this loop, or nothing is relayed any more.
            if ($frozen || ! isset($routes[(int) $socket])) {
                continue;
            }

            [, $other, $fromClient] = $routes[(int) $socket];
            $data = (string) fread($socket, 65536);

            if ($data === '') {
                unset($routes[(int) $socket], $routes[(int) $other]);
                fclose($socket);
                fclose($other);

                continue;
            }

            for ($sent = 0; $sent < strlen($data); $sent += $written) {
                if (($written = (int) @fwrite($other, substr($data, $sent))) < 1) {
                    break;
                }
            }

            $frozen = $fromClient !== $fromServer && str_contains($data, $marker);
        }
    }

    exit;
}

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
