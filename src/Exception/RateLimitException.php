<?php

declare(strict_types=1);

namespace TradersPost\Exception;

/** 429: too many requests. `$retryAfter` is the number of seconds the API asked to wait. The SDK does not wait or retry: you decide. */
class RateLimitException extends ApiErrorException
{
}
