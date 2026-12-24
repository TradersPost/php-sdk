<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

/**
 * A command was refused (an `error` message). The socket stays open. The SDK makes one itself, with the code `no_endpoint`, for a
 * subscription whose endpoint `subscribe()` added and the session has no address for: that endpoint ends and the other goes on.
 */
final class ErrorMessage extends Message
{
    /** Branch on it: `validation_failed`, `not_found`, `insufficient_scope`, `limit_exceeded`, `wrong_endpoint` ... Ignore a code you do not know. */
    public function code(): ?string
    {
        return Fields::string($this->raw, 'code');
    }

    public function message(): ?string
    {
        return Fields::string($this->raw, 'message');
    }

    /** The id of the command that was refused. */
    public function requestId(): ?string
    {
        return Fields::string($this->raw, 'id');
    }
}
