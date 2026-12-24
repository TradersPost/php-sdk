<?php

declare(strict_types=1);

namespace TradersPost\Exception;

use TradersPost\Internal\Traces;

use RuntimeException;

/**
 * What the HTTP client threw, as `getPrevious()` of a `ConnectionException` or a `TimeoutException`: its class, its message (without
 * the user and password of an address) and cURL's error number. The exception itself is not kept: it holds the request, and the request
 * holds your token.
 */
final class TransportError extends RuntimeException
{
    /**
     * @param class-string $class the class of what the HTTP client threw
     * @param int|null     $errno cURL's error number (7 refused, 28 timed out, 60 certificate ...), null when there is none
     */
    public function __construct(public readonly string $class, string $message, public readonly ?int $errno = null)
    {
        parent::__construct($class . ': ' . $message, $errno ?? 0);
        Traces::withoutResumedValues($this);
    }
}
