<?php

declare(strict_types=1);

namespace TradersPost\Exception;

use TradersPost\Model\FieldError;
use TradersPost\Model\SignalError;

/**
 * 422: the request is well formed but a value is refused (an argument the client itself refuses is an `InvalidArgumentException`). `errors()` says which field
 * and why; it is empty for a business refusal (`order_refused` ...), whose reason is `getMessage()` and `$problemCode`.
 */
class ValidationException extends BadRequestException
{
    /** @return list<FieldError|SignalError> a `FieldError` (`getField()`, `getMessage()`) for a refused field, a `SignalError` for a refused signal */
    public function errors(): array
    {
        return array_values($this->problem?->getErrors() ?? []);
    }
}
