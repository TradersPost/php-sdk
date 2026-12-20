<?php

declare(strict_types=1);

namespace TradersPost\Tests\Streaming;

use Amp\Cancellation;
use TradersPost\Streaming\Clock;

use function Amp\delay;

/** Virtual time: a sleep advances the clock at once (one millisecond of real time) and is recorded, so a back-off of 30 seconds costs nothing. */
final class FakeClock implements Clock
{
    public float $time = 1_800_000_000.0;

    /** The interval of the ping timer in these tests: the sleeps of that length are the timer's, not back-offs. */
    public function __construct(private readonly float $pingInterval = 7.0)
    {
    }

    /** @var list<float> the sleeps that were asked for, in order, except the ones of the timers (`$ticks`) */
    public array $sleeps = [];

    public function now(): float
    {
        return $this->time;
    }

    public function sleep(float $seconds, ?Cancellation $cancellation = null): void
    {
        $this->sleeps[] = $seconds;

        if ($seconds >= 1_000_000.0) {
            delay(3600.0, true, $cancellation); // "never" in a test: it ends when the connection does

            return;
        }

        $this->time += $seconds;
        delay(0.001, true, $cancellation);
    }

    /**
     * The back-offs only: the ping timer's sleeps (`$pingInterval`) and the renewal timer's (about a million seconds in these tests) are left out.
     *
     * @return list<float>
     */
    public function backoffs(): array
    {
        return array_values(array_filter($this->sleeps, fn (float $s): bool => abs($s - $this->pingInterval) > 1e-9 && $s < 1_000_000.0));
    }
}
