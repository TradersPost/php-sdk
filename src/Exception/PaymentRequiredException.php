<?php

declare(strict_types=1);

namespace TradersPost\Exception;

/** 402: the plan of the account does not include the API (`api_plan_required`, `api_app_plan_required`). */
class PaymentRequiredException extends ApiErrorException
{
}
