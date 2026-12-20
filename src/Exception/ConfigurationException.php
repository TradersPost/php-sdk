<?php

declare(strict_types=1);

namespace TradersPost\Exception;

/** The client was built without what it needs, such as a token: raised by `new Client()`, before any call is made. */
class ConfigurationException extends TradersPostException
{
}
