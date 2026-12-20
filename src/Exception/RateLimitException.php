<?php

declare(strict_types=1);

namespace TradersPost\Exception;

/** 429: too many requests. `$retryAfter` is the number of seconds to wait. The SDK already waited and retried `maxRetries` times. */
class RateLimitException extends TradersPostException
{
}
