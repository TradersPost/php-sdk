<?php

declare(strict_types=1);

namespace TradersPost\Exception;

use RuntimeException;
use Throwable;
use TradersPost\Internal\Traces;

/**
 * The root of everything the SDK raises: catch this to catch it all. Two branches hang below it:
 *
 * - `ApiErrorException`: the API answered with a failure (status, headers, problem, body, request id, `retryAfter` ...), and its
 *   subclasses (`NotFoundException`, `RateLimitException` ...);
 * - no whole answer (it may have begun): `ConnectionException` (refused, reset, DNS, TLS) and `TimeoutException` (the deadline passed),
 *   both describe the cause in `getPrevious()`
 *   (a `TransportError`);
 * - a stream that ended for good (`Streaming\StreamException`) or one whose package is missing (`Streaming\StreamingDependencyException`);
 * - and mistakes of the caller, raised before anything is sent: `ConfigurationException` and `InvalidArgumentException`;
 *
 * The SDK never retries a call: what to do with a failure is yours to decide. Two flags help:
 *
 * - `isRetryable()` is advice: true where sending the same call again cannot do harm (with the same `$idempotencyKey` for a write);
 * - `$outcomeUnknown` is true only for a write that may have been applied and that the SDK has no definitive answer for (a timeout or
 *   a lost connection after the request was sent, a cancellation, a 2xx that could not be read, a 408, a bare 502, 503 or 504, and any
 *   5xx to an order or a position close). When it is true the call may have been applied: read the
 *   state, or repeat it with the same idempotency key; never repeat it with a new key.
 *   A write answered 409 `idempotency_in_progress` (its key is in progress or kept) is unknown too: that answer does not say
 *   whether the first call was applied.
 *
 * `isRetryable()` and `$outcomeUnknown` are never both true. `$idempotencyKey` is the key that was sent with a write (null for a read).
 */
class TradersPostException extends RuntimeException
{
    public function __construct(
        string $message,
        ?Throwable $previous = null,
        private readonly bool $retryable = false,
        public readonly bool $outcomeUnknown = false,
        public readonly ?string $idempotencyKey = null,
        int $code = 0,
    ) {
        parent::__construct($message, $code, $previous);
        Traces::withoutResumedValues($this);
    }

    /** Advice, not an action: whether sending this very call again is safe (with the same `$idempotencyKey` for a write). The SDK never retries by itself. */
    public function isRetryable(): bool
    {
        return $this->retryable && ! $this->outcomeUnknown;
    }
}
