<?php

declare(strict_types=1);

namespace TradersPost\Exception;

/** 400: the request is malformed (a bad cursor, an invalid Idempotency-Key ...); read `$problemCode`. `ValidationException` (422) is its sibling, not a kind of it. */
class BadRequestException extends ApiErrorException
{
}
