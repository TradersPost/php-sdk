<?php

// A blocking HTTP server on 127.0.0.1 that answers with bytes of the test's choosing: `php raw-server.php [<base64 answer>] [<end>]`. Prints
// its port. A request with an `X-Raw` header is answered with that (base64) instead. `<end>` says what follows the answer: `close` (the
// default), `reset` (the request body is left unread, so closing sends a reset) or `stall` (the connection is held until the client leaves).
declare(strict_types=1);

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);

fwrite(STDOUT, (string) parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT) . "\n");
fflush(STDOUT);

$end = $argv[2] ?? 'close';

while ($connection = @stream_socket_accept($server, 15)) {
    stream_set_read_buffer($connection, 0);
    $head = '';

    while (!str_ends_with($head, "\r\n\r\n") && ($byte = fread($connection, 1)) !== false && $byte !== '') {
        $head .= $byte;
    }

    $left = preg_match('/content-length: (\d+)/i', $head, $length) === 1 ? (int) $length[1] : 0;

    while ($end !== 'reset' && $left > 0 && ($chunk = fread($connection, $left)) !== false && $chunk !== '') {
        $left -= strlen($chunk);
    }

    fwrite($connection, (string) base64_decode(preg_match('/x-raw: (\S+)/i', $head, $raw) === 1 ? $raw[1] : ($argv[1] ?? ''), true));

    if ($end === 'reset') {
        usleep(100_000); // the client reads the answer before the reset arrives
    }

    while ($end === 'stall' && ($chunk = fread($connection, 8192)) !== false && $chunk !== '') {
    }

    fclose($connection);
}
