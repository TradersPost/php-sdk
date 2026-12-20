<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use Amp\Cancellation;

use function Amp\delay;

/** The real clock; a sleep yields to the event loop and ends as soon as its cancellation does. */
final class SystemClock implements Clock
{
    public function now(): float
    {
        return microtime(true);
    }

    public function sleep(float $seconds, ?Cancellation $cancellation = null): void
    {
        delay(max(0.0, $seconds), true, $cancellation);
    }
}
