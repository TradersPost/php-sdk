<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

/** The answer to a subscription the stream sent. */
final class Subscribed extends Message
{
    /** The id of the `subscribe` this answers (`s1`, `s2` ... in the order of your subscriptions). */
    public function requestId(): ?string
    {
        return Fields::string($this->raw, 'id');
    }

    public function subscriptionId(): ?string
    {
        return Fields::string($this->raw, 'subscription_id');
    }

    /** @return list<string> */
    public function channels(): array
    {
        return Fields::strings($this->raw, 'channels');
    }

    /**
     * The market data feeds the subscription named, each with its `state` (`active` or `unavailable`).
     *
     * @return list<array<string, mixed>>
     */
    public function sources(): array
    {
        return Fields::maps($this->raw, 'sources');
    }

    /**
     * Symbols that were not subscribed and why (`invalid_symbol`).
     *
     * @return list<array<string, mixed>>
     */
    public function rejectedSymbols(): array
    {
        return Fields::maps($this->raw, 'rejected_symbols');
    }
}
