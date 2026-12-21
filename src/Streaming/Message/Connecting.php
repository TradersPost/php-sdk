<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

use TradersPost\Streaming\Endpoint;

/** Made by the SDK: a session is being opened and the socket connected. It comes before every try, the first one included. */
final class Connecting extends StateMessage
{
    public static function of(Endpoint $endpoint, int $attempt): self
    {
        return new self($endpoint, ['type' => 'client.connecting', 'attempt' => $attempt]);
    }

    /** 1 for the first try. It starts again at 1 after a connection that stayed up. */
    public function attempt(): int
    {
        return Fields::int($this->raw, 'attempt') ?? 0;
    }
}
