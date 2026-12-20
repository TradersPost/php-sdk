<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

/**
 * The whole state of the `orders` or `positions` of one account: replace what you hold with it. A large state comes in chunks that share one
 * `seq`: it is whole when `parts()` chunks have arrived.
 */
final class Snapshot extends AccountMessage
{
    public function subscriptionId(): ?string
    {
        return Fields::string($this->raw, 'subscription_id');
    }

    /** `orders` or `positions`. */
    public function stream(): ?string
    {
        return Fields::string($this->raw, 'stream');
    }

    public function seq(): ?int
    {
        return Fields::int($this->raw, 'seq');
    }

    public function asOf(): ?string
    {
        return Fields::string($this->raw, 'as_of');
    }

    /** Why it was sent: `subscribe`, `upstream_reconnected`, `client_requested` or `access_changed`. */
    public function reason(): ?string
    {
        return Fields::string($this->raw, 'reason');
    }

    /** Which chunk this is, from 1. */
    public function part(): ?int
    {
        return Fields::int($this->raw, 'part');
    }

    public function parts(): ?int
    {
        return Fields::int($this->raw, 'parts');
    }

    /**
     * The orders or positions of this chunk.
     *
     * @return list<array<string, mixed>>
     */
    public function items(): array
    {
        return Fields::maps($this->raw, 'data');
    }
}
