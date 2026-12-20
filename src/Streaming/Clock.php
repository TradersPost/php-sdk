<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use Amp\Cancellation;

/** Time for the stream: the wall clock and an interruptible sleep. Inject another to test back-off and renewal without waiting. */
interface Clock
{
    /** Seconds since the Unix epoch, with a fraction. */
    public function now(): float;

    /**
     * Suspend the current fiber.
     *
     * @throws \Amp\CancelledException when `$cancellation` is cancelled first
     */
    public function sleep(float $seconds, ?Cancellation $cancellation = null): void;
}
