<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

/** The health of one of TradersPost's market data feeds. */
final class SourceStatus extends Message
{
    public function source(): ?string
    {
        return Fields::string($this->raw, 'source');
    }

    public function channel(): ?string
    {
        return Fields::string($this->raw, 'channel');
    }

    public function state(): ?string
    {
        return Fields::string($this->raw, 'state');
    }

    public function knownState(): ?StreamState
    {
        $state = $this->state();

        return $state === null ? null : StreamState::tryFrom($state);
    }

    public function reason(): ?string
    {
        return Fields::string($this->raw, 'reason');
    }
}
