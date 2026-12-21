<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

use TradersPost\Model\Order;
use TradersPost\Model\Position;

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

    /**
     * The orders of an `orders` snapshot as the model `orders()->list()` returns; empty for a `positions` snapshot.
     *
     * @return list<Order>
     */
    public function orders(): array
    {
        return $this->stream() === 'orders' ? array_values(array_filter(array_map(static fn (array $item): ?Order => Typed::order($item), $this->items()))) : [];
    }

    /**
     * The positions of a `positions` snapshot as the model `positions()->list()` returns; empty for an `orders` snapshot.
     *
     * @return list<Position>
     */
    public function positions(): array
    {
        return $this->stream() === 'positions' ? array_values(array_filter(array_map(static fn (array $item): ?Position => Typed::position($item), $this->items()))) : [];
    }
}
