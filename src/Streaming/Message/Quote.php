<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

/** The latest quote of a symbol. Prices are decimal strings: keep them as strings or use a decimal library, not float. */
final class Quote extends Message
{
    /** @return list<string> the ids of the subscriptions this frame is for */
    public function subscriptions(): array
    {
        return Fields::strings($this->raw, 'subscriptions');
    }

    /**
     * Where the quote came from: an account (`connection_account_id`, `mode`, `broker_slug`, `platform_broker_slug`) or a market data feed (`source`).
     *
     * @return array<string, mixed>
     */
    public function source(): array
    {
        return Fields::map($this->raw, 'source');
    }

    /**
     * The members of the quote (`symbol`, `asset_class`, `bid`, `ask`, `last`, `mark`, `quoted_at`, `status`, `source`).
     *
     * @return array<string, mixed>
     */
    public function data(): array
    {
        return Fields::map($this->raw, 'data');
    }

    public function symbol(): ?string
    {
        return Fields::string($this->data(), 'symbol');
    }

    public function bid(): ?string
    {
        return Fields::string($this->data(), 'bid');
    }

    public function ask(): ?string
    {
        return Fields::string($this->data(), 'ask');
    }

    public function last(): ?string
    {
        return Fields::string($this->data(), 'last');
    }

    public function mark(): ?string
    {
        return Fields::string($this->data(), 'mark');
    }

    /** `realtime`, `delayed`, `unknown` or `not_found`, as the broker says. */
    public function status(): ?string
    {
        return Fields::string($this->data(), 'status');
    }
}
