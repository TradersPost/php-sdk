<?php

declare(strict_types=1);

namespace TradersPost\Exception;

/**
 * The `tokenProvider` of the client threw, or returned something that is not a token: the call was not sent, so nothing was applied.
 * `getPrevious()` is what the provider threw. A stream that has been connected tries again after its back-off.
 */
class TokenProviderException extends ConfigurationException
{
}
