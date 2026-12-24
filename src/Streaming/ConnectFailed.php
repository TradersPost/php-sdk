<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use TradersPost\Internal\Traces;

use RuntimeException;
use Throwable;

/** No socket could be opened (connection refused, DNS, TLS). The stream backs off and tries again. */
final class ConnectFailed extends RuntimeException
{
    public function __construct(string $message = 'The stream could not connect.', ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        Traces::withoutResumedValues($this);
    }
}
