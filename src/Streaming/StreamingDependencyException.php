<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use TradersPost\Exception\TradersPostException;

/** Streaming needs a package that is not installed: `composer require amphp/websocket-client`. */
final class StreamingDependencyException extends TradersPostException
{
}
