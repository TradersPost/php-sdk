<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

/** A position changed: the position after the change (`closed` is true in it when the position is gone). */
final class PositionEvent extends AccountMessage
{
    public function seq(): ?int
    {
        return Fields::int($this->raw, 'seq');
    }

    /** @return list<string> */
    public function subscriptions(): array
    {
        return Fields::strings($this->raw, 'subscriptions');
    }

    /**
     * The `data` of the frame as it came.
     *
     * @return array<string, mixed>
     */
    public function position(): array
    {
        return Fields::map($this->raw, 'data');
    }

    /** The change as a `PositionChange` (symbol, side, quantity, `closed` and a nullable average entry price), or null for a frame of another shape. */
    public function toPosition(): ?PositionChange
    {
        return PositionChange::fromArray($this->position());
    }

    /** True when the position is gone. */
    public function closed(): bool
    {
        return ($this->position()['closed'] ?? false) === true;
    }
}
