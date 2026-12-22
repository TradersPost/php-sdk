<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use RuntimeException;
use Throwable;

/**
 * A stream ended for good on one endpoint: the iteration throws it once, after every message that was read before it. It never carries a
 * ticket or token. `$reason` says why, `$closeCode` is the WebSocket close code when there was one, and
 * `$requestId` the id of the refused `subscribe` (`s1`, `s2` ... in the order of your subscriptions of that endpoint).
 */
final class StreamException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly Endpoint $endpoint,
        public readonly StopReason $reason,
        public readonly ?int $closeCode = null,
        ?Throwable $previous = null,
        public readonly ?string $requestId = null,
    ) {
        parent::__construct($message, $closeCode ?? 0, $previous);
    }
}
