<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use InvalidArgumentException;

/** How a stream behaves. The defaults are the streaming guide's; change them only in a test. */
final class StreamOptions
{
    /** @var \Closure(): float */
    public readonly \Closure $random;

    /**
     * @param int             $queueSize         messages held between the socket and your loop; when it is full the socket stops being read (TCP backpressure), and a consumer that stays behind is cut off by the server (close code 4509) and reconnected, with fresh snapshots
     * @param float           $pingInterval      seconds between the JSON `ping`s that tell a live connection from a dead one
     * @param float           $silenceTimeout    seconds with nothing received after which the connection is dead and is replaced
     * @param float           $renewLead         seconds before the session ends at which its ticket is renewed (`reauthorize`)
     * @param float           $stableAfter       seconds a connection must have stayed up for the back-off to start again from one second
     * @param bool            $reconnectOnReplaced reconnect after close code 4409 (a newer connection took this one's place) instead of throwing `StreamException`
     * @param int|null        $maxAttempts       give up (`StopReason::GaveUp`) after this many failed connects in a row; null never gives up
     * @param (\Closure(): float)|null $random   a number in [0, 1) for the jitter; `mt_rand` by default
     */
    public function __construct(
        public readonly int $queueSize = 1000,
        public readonly float $pingInterval = 20.0,
        public readonly float $silenceTimeout = 60.0,
        public readonly float $renewLead = 180.0,
        public readonly float $stableAfter = 30.0,
        public readonly bool $reconnectOnReplaced = false,
        public readonly ?int $maxAttempts = null,
        ?\Closure $random = null,
    ) {
        if ($queueSize < 1 || $pingInterval <= 0 || $silenceTimeout <= 0 || $renewLead < 0 || ($maxAttempts !== null && $maxAttempts < 1)) {
            throw new InvalidArgumentException('Stream options out of range.');
        }

        $this->random = $random ?? static fn (): float => mt_rand() / (mt_getrandmax() + 1);
    }
}
