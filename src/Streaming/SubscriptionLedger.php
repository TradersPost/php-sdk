<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

/**
 * Which subscriptions of a stream the server has accepted, refused or not answered yet, over every endpoint: a stream left with none that
 * is accepted or pending has nothing to deliver.
 *
 * @internal
 */
final class SubscriptionLedger
{
    private const PENDING = 0;

    private const ACCEPTED = 1;

    private const REFUSED = 2;

    private const ENDED = 3;

    /** @var array<string, array<string, int>> the state of each request id, by endpoint */
    private array $states = [];

    /** @var array<string, array<string, string>> the request id of each subscription id, by endpoint */
    private array $ids = [];

    /** @param list<string> $requestIds */
    public function add(Endpoint $endpoint, array $requestIds): void
    {
        $this->states[$endpoint->value] = array_fill_keys($requestIds, self::PENDING);
    }

    public function accepted(Endpoint $endpoint, string $requestId, ?string $subscriptionId): void
    {
        if (isset($this->states[$endpoint->value][$requestId])) {
            $this->states[$endpoint->value][$requestId] = self::ACCEPTED;

            if ($subscriptionId !== null) {
                $this->ids[$endpoint->value][$subscriptionId] = $requestId;
            }
        }
    }

    /** Records an `error` for a request. True when it refused a pending subscription and no other one is accepted or pending. */
    public function refusedTheLast(Endpoint $endpoint, string $requestId): bool
    {
        if (($this->states[$endpoint->value][$requestId] ?? null) !== self::PENDING) {
            return false;
        }

        $this->states[$endpoint->value][$requestId] = self::REFUSED;

        foreach ($this->states as $states) {
            if (in_array(self::PENDING, $states, true) || in_array(self::ACCEPTED, $states, true)) {
                return false;
            }
        }

        return true;
    }

    /** The server ended a subscription itself (`unsubscribed`). */
    public function ended(Endpoint $endpoint, string $subscriptionId): void
    {
        $requestId = $this->ids[$endpoint->value][$subscriptionId] ?? null;

        if ($requestId !== null) {
            $this->states[$endpoint->value][$requestId] = self::ENDED;
        }
    }

    /** The connection ended: every subscription is sent again after the next `hello`. */
    public function disconnected(Endpoint $endpoint): void
    {
        $this->states[$endpoint->value] = array_fill_keys(array_keys($this->states[$endpoint->value] ?? []), self::PENDING);
    }

    /** The endpoint will not be connected again. */
    public function closed(Endpoint $endpoint): void
    {
        $this->states[$endpoint->value] = [];
    }
}
