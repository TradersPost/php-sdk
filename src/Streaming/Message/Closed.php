<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

use TradersPost\Streaming\Endpoint;

/** Made by the SDK: a connected socket ended. `Reconnecting` follows when the stream will try again, or the iteration ends. */
final class Closed extends StateMessage
{
    public static function of(Endpoint $endpoint, ?int $code): self
    {
        return new self($endpoint, ['type' => 'client.closed', 'code' => $code]);
    }

    /** The WebSocket close code (1000, 4410 ...), null when the connection broke without one. */
    public function code(): ?int
    {
        return Fields::int($this->raw, 'code');
    }
}
