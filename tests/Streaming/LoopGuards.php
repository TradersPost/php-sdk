<?php

declare(strict_types=1);

namespace TradersPost\Tests\Streaming;

use Revolt\EventLoop;

/** A test's watchdog timers: each one stops a stream that never ends, and `cancelGuards()` (call it from `tearDown`) removes the ones a passing or failing test left behind. */
trait LoopGuards
{
    /** @var list<string> */
    private array $guards = [];

    /** Run `$onTimeout` after `$seconds` of the loop's time, unless the test ends first. */
    private function guard(float $seconds, \Closure $onTimeout): void
    {
        $this->guards[] = EventLoop::delay($seconds, $onTimeout);
    }

    private function cancelGuards(): void
    {
        foreach ($this->guards as $id) {
            EventLoop::cancel($id);
        }

        $this->guards = [];
    }
}
