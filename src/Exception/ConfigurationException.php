<?php

declare(strict_types=1);

namespace TradersPost\Exception;

/** The client was built without what it needs, such as a token, or with an option out of range: raised by `new Client()`, before any call is made. It is not an API error. */
class ConfigurationException extends TradersPostException
{
}
