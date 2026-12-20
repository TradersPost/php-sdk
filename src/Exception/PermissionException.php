<?php

declare(strict_types=1);

namespace TradersPost\Exception;

/** 403: the token lacks a scope or the account may not do this, or 402: the plan of the account does not include the API (`api_plan_required`). */
class PermissionException extends TradersPostException
{
}
