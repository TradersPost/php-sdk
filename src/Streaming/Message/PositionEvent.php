<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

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
}
