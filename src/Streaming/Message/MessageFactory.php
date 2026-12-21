<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

use TradersPost\Streaming\Endpoint;

/** @internal */
final class MessageFactory
{
    /** @param array<string, mixed> $raw */
    public static function make(Endpoint $endpoint, array $raw): Message
    {
        return match (Fields::string($raw, 'type')) {
            'hello' => new Hello($endpoint, $raw),
            'subscribed' => new Subscribed($endpoint, $raw),
            'quote' => new Quote($endpoint, $raw),
            'order' => new OrderEvent($endpoint, $raw),
            'position' => new PositionEvent($endpoint, $raw),
            'snapshot' => new Snapshot($endpoint, $raw),
            'account.status' => new AccountStatus($endpoint, $raw),
            'source.status' => new SourceStatus($endpoint, $raw),
            'access.changed' => new AccessChanged($endpoint, $raw),
            'goodbye' => new Goodbye($endpoint, $raw),
            'error' => new ErrorMessage($endpoint, $raw),
            default => new Unknown($endpoint, $raw),
        };
    }
}
