<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

/** A message about one connection account. */
abstract class AccountMessage extends Message
{
    public function connectionAccountId(): ?string
    {
        return Fields::string($this->raw, 'connection_account_id');
    }

    /** `paper` or `live`. */
    public function mode(): ?string
    {
        return Fields::string($this->raw, 'mode');
    }

    public function brokerSlug(): ?string
    {
        return Fields::string($this->raw, 'broker_slug');
    }

    public function platformBrokerSlug(): ?string
    {
        return Fields::string($this->raw, 'platform_broker_slug');
    }
}
