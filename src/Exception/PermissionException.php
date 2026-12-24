<?php

declare(strict_types=1);

namespace TradersPost\Exception;

use TradersPost\Model\TokenScope;

/** 403: the token lacks a scope (`insufficient_scope`) or the account may not do this. */
class PermissionException extends ApiErrorException
{
    /** @return list<string> the scopes the call needs, when the problem lists them (`required_scopes`) */
    public function requiredScopes(): array
    {
        // the raw value holds the string of a scope this version of the SDK does not know; a known one is an enum
        $scopes = (array) $this->problem?->rawValue('required_scopes');

        return array_values(array_map(static fn (mixed $scope): string => $scope instanceof TokenScope ? $scope->value : (string) $scope, $scopes));
    }
}
