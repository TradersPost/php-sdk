<?php

declare(strict_types=1);

namespace TradersPost\Exception;

/** The client refused to send a call because an argument is not one the API accepts (a value out of range, a required field missing, a forbidden header): nothing reached the API. It is not an API error. */
class InvalidArgumentException extends TradersPostException
{
}
