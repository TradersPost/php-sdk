<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

use TradersPost\Streaming\Endpoint;

/**
 * A message of a stream. Every one keeps what the server sent in `$raw` (decimals are strings, as everywhere in the API), so a field this SDK
 * has no accessor for is still there. A message type the SDK does not know is an `Unknown`, never an error.
 */
abstract class Message
{
    /** @param array<string, mixed> $raw the decoded JSON object */
    final public function __construct(public readonly Endpoint $endpoint, public readonly array $raw)
    {
    }

    /** The `type` of the message, as the server sent it (`quote`, `order`, `hello` ...). */
    public function type(): string
    {
        return Fields::string($this->raw, 'type') ?? '';
    }

    /** When the server sent it (UTC, ISO 8601). */
    public function ts(): ?string
    {
        return Fields::string($this->raw, 'ts');
    }
}
