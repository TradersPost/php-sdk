<?php

// A blocking HTTP server on 127.0.0.1 that counts the requests it receives: `php reuse-server.php`. Prints its port. The first request of
// a connection is answered with the count as the refresh token, and the connection is kept; a second request on it is counted and the
// connection dropped without an answer, which curl answers by sending the request again on a new one.
declare(strict_types=1);

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);

fwrite(STDOUT, (string) parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT) . "\n");
fflush(STDOUT);

$read = static function ($connection): bool {
    $head = '';

    while (! str_contains($head, "\r\n\r\n") || (preg_match('/content-length: (\d+)/i', $head, $length) === 1 && strlen(explode("\r\n\r\n", $head, 2)[1]) < (int) $length[1])) {
        $chunk = fread($connection, 8192);

        if ($chunk === false || $chunk === '') {
            return false;
        }

        $head .= $chunk;
    }

    return true;
};

$seen = 0;
$open = [];

while (true) {
    $ready = [$server, ...$open];
    $write = $except = null;

    if (stream_select($ready, $write, $except, 15) < 1) {
        exit;
    }

    foreach ($ready as $socket) {
        if ($socket === $server) {
            $connection = stream_socket_accept($server);

            if ($read($connection)) {
                $body = '{"access_token":"new","refresh_token":"seen-' . ++$seen . '"}';
                fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
                $open[(int) $connection] = $connection;
            }

            continue;
        }

        if ($read($socket)) {
            ++$seen;
        }

        unset($open[(int) $socket]);
        fclose($socket);
    }
}
