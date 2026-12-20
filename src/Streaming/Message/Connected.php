<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

use TradersPost\Streaming\Endpoint;

/** Made by the SDK: the server said `hello` and your subscriptions are being sent. A `Reconnected` follows it on every connection after the first. */
final class Connected extends StateMessage
{
    public static function of(Endpoint $endpoint, int $connection): self
    {
        return new self($endpoint, ['type' => 'client.connected', 'connection' => $connection]);
    }

    /** How many connections this endpoint has had, counting this one (1 for the first). */
    public function connection(): int
    {
        return Fields::int($this->raw, 'connection') ?? 0;
    }
}
