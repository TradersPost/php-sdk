<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use Amp\Cancellation;

interface Connector
{
    /**
     * Open a socket on `$url`, offering the subprotocol and the ticket as `Authorization: Bearer <ticket>`. The ticket never goes in the URL.
     *
     * @throws HandshakeFailed the server answered the upgrade with a status other than 101
     * @throws ConnectFailed   no connection could be made (refused, DNS, TLS)
     * @throws \Amp\CancelledException
     */
    public function connect(string $url, string $ticket, string $subprotocol, ?Cancellation $cancellation = null): Connection;
}
