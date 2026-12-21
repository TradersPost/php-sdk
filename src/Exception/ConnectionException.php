<?php

declare(strict_types=1);

namespace TradersPost\Exception;

/** No answer arrived: the API could not be reached or the connection broke (refused, reset, DNS, TLS). `getPrevious()` is the cause. The SDK does not retry. For a write that may have reached the API `$outcomeUnknown` is true: read the state, or send it again with the same `$idempotencyKey`. */
class ConnectionException extends TradersPostException
{
}
