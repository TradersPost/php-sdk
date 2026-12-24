<?php

// A blocking HTTP server on 127.0.0.1 for one request: `php slow-server.php drip|big`. Prints its port. `drip` answers the status line and then
// one header every tenth of a second for twenty seconds; `big` answers 3 MiB of body.
declare(strict_types=1);

[, $mode] = $argv;

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);

fwrite(STDOUT, (string) parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT) . "\n");
fflush(STDOUT);

$connection = @stream_socket_accept($server, 15);

if ($connection !== false) {
    $head = '';

    while (! str_contains($head, "\r\n\r\n") && ($chunk = fread($connection, 8192)) !== false && $chunk !== '') {
        $head .= $chunk;
    }

    if ($mode === 'drip') {
        @fwrite($connection, "HTTP/1.1 200 OK\r\n");

        for ($i = 0; $i < 200; ++$i) {
            usleep(100000);

            if (@fwrite($connection, 'X-Drip-' . $i . ": x\r\n") === false) {
                break;
            }
        }
    } else {
        $body = '{"issuer":"' . str_repeat('a', 3 * 1048576) . '"}';

        @fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n");

        for ($offset = 0; $offset < strlen($body); $offset += 65536) {
            if (@fwrite($connection, substr($body, $offset, 65536)) === false) {
                break;
            }
        }
    }

    fclose($connection);
}
