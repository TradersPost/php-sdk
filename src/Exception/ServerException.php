<?php

declare(strict_types=1);

namespace TradersPost\Exception;

/** 5xx: TradersPost or a broker failed. A retry may succeed (`isRetryable()`); check the state first for an order, a 5xx may have been applied. */
class ServerException extends TradersPostException
{
}
