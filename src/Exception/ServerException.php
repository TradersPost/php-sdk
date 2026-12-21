<?php

declare(strict_types=1);

namespace TradersPost\Exception;

/** 5xx: TradersPost or a broker failed. Sending the call again may succeed (`isRetryable()` is a hint); for a write read `$outcomeUnknown` first: a 5xx may have been applied. */
class ServerException extends ApiErrorException
{
}
