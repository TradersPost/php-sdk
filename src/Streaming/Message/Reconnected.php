<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

use TradersPost\Streaming\Endpoint;

/**
 * Made by the SDK, not the server: the endpoint's socket was replaced by a new one and has said hello. Messages may have been missed in
 * between: replace what you hold with the snapshots that follow (trading), or wait for the next quote.
 */
final class Reconnected extends StateMessage
{
    public static function of(Endpoint $endpoint, int $connection, ?int $closeCode): self
    {
        return new self($endpoint, ['type' => 'client.reconnected', 'connection' => $connection, 'close_code' => $closeCode]);
    }

    /** How many connections this endpoint has had, counting this one (2 for the first reconnect). */
    public function connection(): int
    {
        return Fields::int($this->raw, 'connection') ?? 0;
    }

    /** The close code of the connection it replaced, null when it ended without one. */
    public function previousCloseCode(): ?int
    {
        return Fields::int($this->raw, 'close_code');
    }
}
