<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

/** The server is about to close the socket; the stream reconnects (or stops) by the close code that follows. */
final class Goodbye extends Message
{
    /** `going_away`, `replaced`, `session_expired`, `access_removed` or `idle`. */
    public function reason(): ?string
    {
        return Fields::string($this->raw, 'reason');
    }

    public function reconnectAfterMs(): ?int
    {
        return Fields::int($this->raw, 'reconnect_after_ms');
    }
}
