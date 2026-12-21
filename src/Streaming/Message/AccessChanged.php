<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

/** The accounts the credential may stream changed. `grantVersion()` is a hash: compare it for equality only. */
final class AccessChanged extends Message
{
    public function grantVersion(): ?string
    {
        return Fields::string($this->raw, 'grant_version');
    }
}
