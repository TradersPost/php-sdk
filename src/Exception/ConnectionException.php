<?php

declare(strict_types=1);

namespace TradersPost\Exception;

/** No whole answer arrived: the API could not be reached, or the connection broke (refused, reset, DNS, TLS), possibly after the answer had begun. `getPrevious()` is the cause, a `TransportError` with the class, message and cURL error number of what the HTTP client threw. The SDK does not retry. For a write that may have reached the API `$outcomeUnknown` is true: read the state, or send it again with the same `$idempotencyKey`. */
class ConnectionException extends TradersPostException
{
}
