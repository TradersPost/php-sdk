<?php

declare(strict_types=1);

namespace TradersPost\Exception;

/** The deadline of the call passed (the connection, the headers or the body took too long). `getPrevious()` is the cause, a `TransportError` with the class, message and cURL error number of what the HTTP client threw. The SDK does not retry. For a write `$outcomeUnknown` is true unless the connection was never made: read the state, or send it again with the same `$idempotencyKey`. */
class TimeoutException extends TradersPostException
{
}
