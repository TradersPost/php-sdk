<?php

declare(strict_types=1);

namespace TradersPost\Exception;

/** 403: the token lacks a scope (`insufficient_scope`) or the account may not do this. */
class PermissionException extends ApiErrorException
{
    /** @return list<string> the scopes the call needs, when the problem lists them (`required_scopes`) */
    public function requiredScopes(): array
    {
        return array_values(array_map('strval', $this->problem?->getRequiredScopes() ?? []));
    }
}
