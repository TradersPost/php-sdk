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

    /** @var array<string, array<string, Subscription>> what to send after each `hello`, by endpoint and request id */
    private array $subscriptions = [];

    private int $requests = 0;

    /** Whether some connection of the stream, on either endpoint, has said `hello`. */
    public bool $greeted = false;

    /** Whether an endpoint met an end of the whole stream and is still closing: a subscription made now would never be sent. */
    public bool $over = false;

    /** @return string the request id: `s1`, `s2` ... in the order of the subscriptions of the stream */
    public function add(Subscription $subscription): string
    {
        $id = 's' . ++$this->requests;
        $this->subscriptions[$subscription->endpoint->value][$id] = $subscription;
        $this->states[$subscription->endpoint->value][$id] = self::PENDING;

        return $id;
    }

    /** Holds another subscription under a request id: what is sent from here on. */
    public function replace(string $requestId, Subscription $subscription): void
    {
        if (isset($this->subscriptions[$subscription->endpoint->value][$requestId])) {
            $this->subscriptions[$subscription->endpoint->value][$requestId] = $subscription;
        }
    }

    /** Whether a subscription still waits for its answer. */
    public function isPending(Endpoint $endpoint, string $requestId): bool
    {
        return ($this->states[$endpoint->value][$requestId] ?? null) === self::PENDING;
    }

    /**
     * The caller ended a subscription.
     *
     * @return array{Endpoint, ?string, bool}|null its endpoint, the id the server gave it on this connection and whether it still waits for
     *                                             its answer; null when the request id names none
     */
    public function remove(string $requestId): ?array
    {
        foreach ($this->subscriptions as $name => $subscriptions) {
            if (!isset($subscriptions[$requestId])) {
                continue;
            }

            $subscriptionId = array_search($requestId, $this->ids[$name] ?? [], true);
            $state = $this->states[$name][$requestId] ?? null;
            unset($this->subscriptions[$name][$requestId], $this->states[$name][$requestId]);

            if ($subscriptionId !== false) {
                unset($this->ids[$name][$subscriptionId]);
            }

            return [Endpoint::from($name), $state === self::ACCEPTED && $subscriptionId !== false ? (string) $subscriptionId : null, $state === self::PENDING];
        }

        return null;
    }

    /** @return list<Endpoint> the endpoints that have a subscription */
    public function endpoints(): array
    {
        return array_map(Endpoint::from(...), array_keys(array_filter($this->subscriptions)));
    }

    /** @return array<string, Subscription> the subscriptions of the endpoint, by request id */
    public function subscriptions(Endpoint $endpoint): array
    {
        return $this->subscriptions[$endpoint->value] ?? [];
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

    /** Whether a subscription of the endpoint is accepted or still waiting for its answer. */
    public function isLive(Endpoint $endpoint): bool
    {
        $states = $this->states[$endpoint->value] ?? [];

        return in_array(self::PENDING, $states, true) || in_array(self::ACCEPTED, $states, true);
    }

    /** Whether a subscription of another endpoint is accepted or still waiting for its answer. */
    public function liveElsewhere(Endpoint $endpoint): bool
    {
        foreach (Endpoint::cases() as $other) {
            if ($other !== $endpoint && $this->isLive($other)) {
                return true;
            }
        }

        return false;
    }

    /** The connection ended: every subscription is sent again after the next `hello`. */
    public function disconnected(Endpoint $endpoint): void
    {
        $this->states[$endpoint->value] = array_fill_keys(array_keys($this->states[$endpoint->value] ?? []), self::PENDING);
        unset($this->ids[$endpoint->value]);
    }

    /** The endpoint will not be connected again. */
    public function closed(Endpoint $endpoint): void
    {
        unset($this->states[$endpoint->value], $this->ids[$endpoint->value], $this->subscriptions[$endpoint->value]);
    }
}
