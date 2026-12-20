<?php

declare(strict_types=1);

namespace TradersPost\Exception;

/** 409: the call conflicts with the state of the object, or with another call that uses the same Idempotency-Key. */
class ConflictException extends TradersPostException
{
}
