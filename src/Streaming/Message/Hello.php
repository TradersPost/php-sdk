<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

/** The first message of a socket. */
final class Hello extends Message
{
    public function sessionId(): ?string
    {
        return Fields::string($this->raw, 'session_id');
    }

    /** When the session ends unless it is renewed; the stream renews it by itself. */
    public function expiresAt(): ?string
    {
        return Fields::string($this->raw, 'expires_at');
    }

    public function heartbeatIntervalMs(): ?int
    {
        return Fields::int($this->raw, 'heartbeat_interval_ms');
    }

    /**
     * The accounts the credential may stream and what this endpoint carries for each.
     *
     * @return list<array<string, mixed>>
     */
    public function accounts(): array
    {
        return Fields::maps($this->raw, 'accounts');
    }

    /**
     * TradersPost's own market data feeds (`source`, `channels`) this socket may take, on the market endpoint; empty on the trading endpoint.
     * They are named feeds, not accounts: a TradersPost Paper account is an account that streams quotes without naming one.
     *
     * @return list<array<string, mixed>>
     */
    public function sources(): array
    {
        return Fields::maps($this->raw, 'sources');
    }
}
