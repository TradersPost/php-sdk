<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

use Throwable;
use TradersPost\Streaming\Endpoint;

/**
 * Made by the SDK: the endpoint is not connected and the stream will try again after `delay()` seconds. It is sent before every wait, so a
 * session that cannot be opened (a 503, a refused connection) is visible here instead of as silence.
 */
final class Reconnecting extends StateMessage
{
    private ?Throwable $error = null;

    public static function of(Endpoint $endpoint, int $attempt, float $delay, ?int $closeCode, string $reason, #[\SensitiveParameter] ?Throwable $error = null): self
    {
        $message        = new self($endpoint, ['type' => 'client.reconnecting', 'attempt' => $attempt, 'delay' => $delay, 'close_code' => $closeCode, 'reason' => $reason]);
        $message->error = $error;

        return $message;
    }

    /** What was thrown when the session or the connection could not be opened, with its `getPrevious()`; null for a socket that was closed. */
    public function error(): ?Throwable
    {
        return $this->error;
    }

    /** 1 for the first wait since the last stable connection. */
    public function attempt(): int
    {
        return Fields::int($this->raw, 'attempt') ?? 0;
    }

    /** Seconds until the next try. */
    public function delay(): float
    {
        $delay = $this->raw['delay'] ?? 0.0;

        return is_float($delay) || is_int($delay) ? (float) $delay : 0.0;
    }

    /** The close code of the connection that ended, null when none was connected. */
    public function closeCode(): ?int
    {
        return Fields::int($this->raw, 'close_code');
    }

    /** Why, in words: `closed (1006)`, `the session could not be opened: ...`, `the connection failed` ... Never holds a token. */
    public function reason(): string
    {
        return Fields::string($this->raw, 'reason') ?? '';
    }
}
