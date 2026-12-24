<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use TradersPost\Internal\Traces;

use RuntimeException;
use Throwable;

/** The server refused the WebSocket upgrade: `$status` is the HTTP status (401 bad ticket, 429, 503; any of them may carry `Retry-After`) and `$retryAfter` the seconds it asked to wait. */
final class HandshakeFailed extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly ?int $retryAfter = null, ?Throwable $previous = null)
    {
        parent::__construct(sprintf('The WebSocket handshake was refused with HTTP %d.', $status), $status, $previous);
        Traces::withoutResumedValues($this);
    }
}
