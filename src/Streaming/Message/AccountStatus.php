<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

/** One broker's connection for a channel is connecting, open, reconnecting or closed. A failing broker never closes your socket. */
final class AccountStatus extends AccountMessage
{
    /** `quotes`, `orders` or `positions`. */
    public function channel(): ?string
    {
        return Fields::string($this->raw, 'channel');
    }

    /** As the server sent it, so a state added later is still readable. */
    public function state(): ?string
    {
        return Fields::string($this->raw, 'state');
    }

    public function knownState(): ?StreamState
    {
        $state = $this->state();

        return $state === null ? null : StreamState::tryFrom($state);
    }

    /** Why it is not open (`auth_failed`, `upstream` ...). */
    public function reason(): ?string
    {
        return Fields::string($this->raw, 'reason');
    }

    public function since(): ?string
    {
        return Fields::string($this->raw, 'since');
    }
}
