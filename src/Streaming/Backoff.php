<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

/** The reconnect waits of the streaming guide. */
final class Backoff
{
    /** A `Retry-After` is honoured up to this (one hour): a hostile one of ten years must not stall the stream. */
    public const LONGEST_RETRY_AFTER = 3600;

    /**
     * `min(30 s, 1 s x 2^attempt)` plus up to a second of jitter.
     *
     * @param \Closure(): float $random a number in [0, 1)
     */
    public static function delay(int $attempt, \Closure $random): float
    {
        return min(30.0, 2 ** min($attempt, 10)) + $random();
    }

    /**
     * What a `goodbye` with `reconnect_after_ms` asks: that long, plus jitter of up to half of it again (1.5 times it at most), so the
     * clients that were connected do not return together. An hour at most, as a `Retry-After`.
     *
     * @param \Closure(): float $random a number in [0, 1)
     */
    public static function afterGoodbye(int $reconnectAfterMs, \Closure $random): float
    {
        return min($reconnectAfterMs / 1000 * (1 + 0.5 * $random()), (float) self::LONGEST_RETRY_AFTER);
    }

    /**
     * What `Retry-After` asks of a refused handshake (503 or 429): that many seconds (an hour at most), plus a little jitter.
     *
     * @param \Closure(): float $random a number in [0, 1)
     */
    public static function afterRetryAfter(int $seconds, \Closure $random): float
    {
        return min($seconds, self::LONGEST_RETRY_AFTER) + $random();
    }
}
