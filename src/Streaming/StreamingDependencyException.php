<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use RuntimeException;

/** Streaming needs a package that is not installed: `composer require amphp/websocket-client`. */
final class StreamingDependencyException extends RuntimeException
{
}
