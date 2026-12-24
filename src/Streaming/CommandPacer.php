<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use Amp\Cancellation;
use Amp\CancelledException;

use function Amp\async;

/**
 * The commands of one connection, at a pace the gateway takes: it allows 20 at once and then 10 a second, refuses the rest with
 * `limit_exceeded` and closes a socket that goes on. Here 15 go at once, then one every 125 ms. Pings are not commands.
 *
 * Nothing waits for a command that waits: it is written by a fiber of its own, and dropped when the connection or the stream ends.
 *
 * @internal
 */
final class CommandPacer
{
    private const BURST = 15;

    private const INTERVAL = 0.125;

    private float $allowance = self::BURST;

    private float $at;

    /** @var list<\Closure(): ?string> each gives the text to write when its turn comes, or null when there is nothing to say any more */
    private array $waiting = [];

    private bool $writing = false;

    /** @param \Closure(\Throwable): void $failed told of what a command that waited its turn raised: nobody is calling to catch it */
    public function __construct(private readonly Connection $connection, private readonly Clock $clock, private readonly Cancellation $cancellation, private readonly \Closure $failed)
    {
        $this->at = $clock->now();
    }

    /**
     * @param \Closure(): ?string $command
     * @param bool                $first   ahead of the ones that wait (`reauthorize`: the session runs out)
     */
    public function send(\Closure $command, bool $first = false): void
    {
        $first ? array_unshift($this->waiting, $command) : $this->waiting[] = $command;

        // whoever is writing takes this one in its turn
        if ($this->writing) {
            return;
        }

        $this->writing = true;
        $this->write();

        if ($this->waiting === []) {
            $this->writing = false;

            return;
        }

        async(function (): void {
            try {
                while ($this->waiting !== []) {
                    $this->clock->sleep((1 - $this->allowance) * self::INTERVAL, $this->cancellation);
                    $this->write();
                }
            } catch (CancelledException) {
                // the connection ended: what waits is dropped
            } catch (\Throwable $e) {
                ($this->failed)($e);
            } finally {
                $this->writing = false;
            }
        })->ignore();
    }

    /** Writes what the allowance covers. */
    private function write(): void
    {
        while ($this->waiting !== [] && !$this->cancellation->isRequested()) {
            $now = $this->clock->now();
            $this->allowance = min(self::BURST, $this->allowance + ($now - $this->at) / self::INTERVAL);
            $this->at = $now;

            // a hair under one is a rounding of the sleep that was just made
            if ($this->allowance < 0.999) {
                return;
            }

            $text = array_shift($this->waiting)();

            if ($text !== null) {
                --$this->allowance;
                $this->connection->send($text);
            }
        }
    }
}
