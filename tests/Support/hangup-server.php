<?php

// A blocking HTTP server on 127.0.0.1 for two requests on one connection: `php hangup-server.php <json>`. Prints its port. It answers the first
// with `<json>` and keeps the connection; it reads the second, stops listening and hangs up without an answer. curl then sends the second
// again on a new connection, which is refused.
declare(strict_types=1);

[, $body] = $argv;

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);

fwrite(STDOUT, (string) parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT) . "\n");
fflush(STDOUT);

$connection = @stream_socket_accept($server, 15);

if ($connection !== false) {
    $read = static function () use ($connection): void {
        $head = '';

        while (! str_contains($head, "\r\n\r\n") && ($chunk = fread($connection, 8192)) !== false && $chunk !== '') {
            $head .= $chunk;
        }
    };

    $read();
    fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
    $read();
    fclose($server);
    fclose($connection);
}
