<?php

declare(strict_types=1);

namespace TradersPost\Exception;

/**
 * No answer arrived: the API could not be reached, the connection broke or the call timed out (`$status` is 0). The SDK already retried
 * what it may retry. `isRetryable()` is false for a write that may have reached the API (a timeout, a broken connection): read the
 * state before you send it again.
 */
class ConnectionException extends TradersPostException
{
}
