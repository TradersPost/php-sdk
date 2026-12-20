<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

use TradersPost\Model\Position;

/** A position changed (`closed` is true in it when the position is gone). */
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
     * @return array<string, mixed>
     */
    public function position(): array
    {
        return Fields::map($this->raw, 'data');
    }

    /** The position as the model `positions()->get()` returns (`side`, `quantity` and `averageEntryPrice`), or null for a frame of another shape. */
    public function toPosition(): ?Position
    {
        return Typed::position($this->position());
    }

    /** True when the position is gone. */
    public function closed(): bool
    {
        return ($this->position()['closed'] ?? false) === true;
    }
}
