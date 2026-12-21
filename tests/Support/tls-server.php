<?php

// A blocking HTTPS server on 127.0.0.1 for one request: `php tls-server.php <cert> <key> <body>`. Prints its port, answers 200 with the body, exits.
declare(strict_types=1);

[, $cert, $key, $body] = $argv;

$context = stream_context_create(['ssl' => ['local_cert' => $cert, 'local_pk' => $key, 'allow_self_signed' => false]]);
$server  = stream_socket_server('tls://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);

fwrite(STDOUT, (string) parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT) . "\n");
fflush(STDOUT);

$connection = @stream_socket_accept($server, 15);

if ($connection !== false) {
    $head = '';

    while (! str_contains($head, "\r\n\r\n") && ($chunk = fread($connection, 8192)) !== false && $chunk !== '') {
        $head .= $chunk;
    }

    fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
    fclose($connection);
}
