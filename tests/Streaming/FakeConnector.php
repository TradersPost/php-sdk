<?php

declare(strict_types=1);

namespace TradersPost\Tests\Streaming;

use Amp\Cancellation;
use TradersPost\Streaming\Connection;
use TradersPost\Streaming\Connector;

/** Hands out `FakeConnection`s; `$script` plays the server's side of each (and may throw `HandshakeFailed` or `ConnectFailed`). */
final class FakeConnector implements Connector
{
    /** @var list<array{url: string, ticket: string, subprotocol: string}> */
    public array $calls = [];

    /** @var list<FakeConnection> */
    public array $connections = [];

    /** @param \Closure(FakeConnection, int): void $script called with the new connection and its index */
    public function __construct(private readonly \Closure $script)
    {
    }

    public function connect(string $url, string $ticket, string $subprotocol, ?Cancellation $cancellation = null): Connection
    {
        $index = count($this->calls);
        $this->calls[] = ['url' => $url, 'ticket' => $ticket, 'subprotocol' => $subprotocol];
        $connection = new FakeConnection();
        ($this->script)($connection, $index);
        $this->connections[] = $connection;

        return $connection;
    }
}
