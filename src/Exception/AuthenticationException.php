<?php

declare(strict_types=1);

namespace TradersPost\Exception;

/** 401: the token is missing, wrong, expired or revoked. */
class AuthenticationException extends TradersPostException
{
}
