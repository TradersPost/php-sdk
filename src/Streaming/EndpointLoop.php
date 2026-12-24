<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use DateTimeImmutable;
use Throwable;
use TradersPost\Exception\ApiErrorException;
use TradersPost\Exception\TokenProviderException;
use TradersPost\Exception\TradersPostException;
use TradersPost\Internal\Hidden;
use TradersPost\Model\StreamingEndpoint;
use TradersPost\Model\StreamingSession;
use TradersPost\Streaming\Message\Fields;
use TradersPost\Streaming\Message\Message;
use TradersPost\Streaming\Message\MessageFactory;
use TradersPost\Streaming\Message\Closed;
use TradersPost\Streaming\Message\Connected;
use TradersPost\Streaming\Message\Connecting;
use TradersPost\Streaming\Message\ErrorMessage;
use TradersPost\Streaming\Message\Reconnected;
use TradersPost\Streaming\Message\Reconnecting;

use function Amp\async;

/**
 * One socket on one endpoint, for good: a new session, connect, wait for `hello`, subscribe, ping, renew, and reconnect with a back-off.
 * A ticket works once, so every connection (and every renewal) opens its own session; no library's own reconnect is ever used.
 *
 * @internal
 */
final class EndpointLoop
{
    /** Seconds: the least that passes between the end of a connection (or a failed attempt) and the next one. */
    private const MIN_WAIT = 1.0;

    /** Seconds: the soonest a session is renewed after it starts or is renewed. */
    private const MIN_RENEW_WAIT = 10.0;

    /** Seconds: the wait after the first renewal that failed, which doubles up to `MAX_RENEW_RETRY`. */
    private const RENEW_RETRY = 30.0;

    private const MAX_RENEW_RETRY = 300.0;

    /** The connection that has said `hello`, which takes a subscription as soon as it is made. */
    private ?Connection $live = null;

    /** What writes the commands of the connection that is open. */
    private ?CommandPacer $pacer = null;

    /** @var array<string, true> request ids written on this connection */
    private array $written = [];

    /** @var array<string, true> request ids ended by the caller before the server answered them on this connection */
    private array $withdrawn = [];

    private int $unsubscribes = 0;

    /** A subscription was made after the last connection ended. */
    private bool $added = false;

    private bool $ended = false;

    /** @var array<array-key, array<string, true>> the modes of each account the server lists, by connection account id */
    private array $listed = [];

    /** @var array<array-key, array<string, true>> every account and mode the server has listed to this endpoint */
    private array $everListed = [];

    /** @var array<string, true> request ids that have been sent on some connection */
    private array $sentOnce = [];

    /** @var array<string, true> subscriptions narrowed while unanswered: the server read them after the change */
    private array $narrowed = [];

    /** @var array<string, true> subscriptions of removed accounts only, sent once more so that the refusal tells, then forgotten */
    private array $lost = [];

    /**
     * @param \Closure(?Cancellation): StreamingSession $openSession `POST /v1/streaming/sessions`
     * @param bool                                      $optional    added by `subscribe()`: a session without its address ends it alone
     */
    public function __construct(
        private readonly Endpoint $endpoint,
        private readonly \Closure $openSession,
        private readonly Connector $connector,
        private readonly Clock $clock,
        private readonly StreamOptions $options,
        private readonly SubscriptionLedger $ledger,
        private readonly bool $optional = false,
    ) {
    }

    /** Whether it ended (idle, or an added endpoint the session lacks): the next subscription of the endpoint needs a new loop. */
    public function hasEnded(): bool
    {
        return $this->ended;
    }

    /** A subscription was added to the ledger: send it, unless the next `hello` will. */
    public function subscribed(string $requestId): void
    {
        $this->added = true;

        if ($this->live !== null) {
            $this->send($requestId);
        }
    }

    /** A subscription was removed from the ledger: tell the server, now or when it answers. */
    public function unsubscribed(string $requestId, ?string $subscriptionId, bool $pending): void
    {
        if ($this->live === null) {
            return;
        }

        if ($subscriptionId !== null) {
            $this->sendUnsubscribe($subscriptionId);
        } elseif ($pending && isset($this->written[$requestId])) {
            $this->withdrawn[$requestId] = true;
        }
    }

    /** A subscription counts as sent once it is written; one removed while it waited is never written. */
    private function send(string $requestId): void
    {
        $this->pacer?->send(function () use ($requestId): ?string {
            $subscription = $this->ledger->subscriptions($this->endpoint)[$requestId] ?? null;

            if ($subscription === null) {
                return null;
            }

            $this->sentOnce[$requestId] = $this->written[$requestId] = true;

            return json_encode($subscription->command($requestId), JSON_THROW_ON_ERROR);
        });
    }

    private function sendUnsubscribe(string $subscriptionId): void
    {
        $text = json_encode(['op' => 'unsubscribe', 'id' => 'u' . ++$this->unsubscribes, 'subscription_id' => $subscriptionId], JSON_THROW_ON_ERROR);
        $this->pacer?->send(static fn (): string => $text);
    }

    /**
     * Returns when cancelled, when the server closed the endpoint as idle (4410) with no subscription of it left, or when an endpoint
     * `subscribe()` added has no address in the session while another endpoint is still live.
     *
     * @param \Closure(Message): void $emit
     *
     * @throws StreamException         the endpoint will not be reconnected
     * @throws TradersPostException    the session could not be opened for a reason a retry cannot fix (401, 403, 404, 422 ...)
     */
    public function run(Cancellation $cancel, \Closure $emit): void
    {
        $attempt = 0;
        $connections = 0;
        $previousCode = null;
        $unauthorized = 0; // consecutive handshakes refused with 401
        $emitted = $emit;
        $ledger = $this->ledger;
        $emit = static function (Message $m) use ($emitted, &$unauthorized, $ledger): void {
            if ($m instanceof Connected) {
                $ledger->greeted = true;
                $unauthorized = 0; // the connection reached `hello`
            }

            $emitted($m);
        };

        while (!$cancel->isRequested()) {
            $startedAt = $this->clock->now();
            $connected = false;
            $code = null;
            $wait = null;
            $wanted = true; // whether a subscription was still to be served when the connection ended
            $reason = 'closed';

            $error = null;

            try {
                $emit(Connecting::of($this->endpoint, $attempt + 1));
                $session = ($this->openSession)($cancel);
                $target = $this->target($session);
                $connection = $this->connector->connect($this->options->endpointUrl((string) $target->getUrl()), (string) $target->getTicket(), (string) $session->getSubprotocol(), $cancel);
                $connected = true;
                ++$connections;
                [$code, $wait, $wanted] = $this->serve($connection, $cancel, $emit, $connections, $previousCode);
                $previousCode = $code;
                // said before the reader hears of the close: it may subscribe while this waits for it
                // only ever set: the other endpoint's ordinary close must not take it back
                if ($this->finalReason($code) !== null) {
                    $this->ledger->over = true;
                }

                $emit(Closed::of($this->endpoint, $code));
                $reason = $code === null ? 'the connection ended without a close code' : sprintf('closed (%d)', $code);
            } catch (CancelledException) {
                return;
            } catch (StreamException $e) {
                // an endpoint `subscribe()` added ends alone, unless the stream would be left with no subscription
                if ($e->reason !== StopReason::NoScope || !$this->optional || !$this->ledger->liveElsewhere($this->endpoint)) {
                    throw $e;
                }

                $requestIds = array_keys($this->ledger->subscriptions($this->endpoint));
                $this->ended = true;
                $this->ledger->closed($this->endpoint);

                foreach ($requestIds as $requestId) {
                    $emit(new ErrorMessage($this->endpoint, ['type' => 'error', 'id' => $requestId, 'code' => 'no_endpoint', 'message' => $e->getMessage()]));
                }

                return;
            } catch (TradersPostException $e) {
                // a provider that fails a stream that never connected ends it: once connected it is retried, like any other failure to connect
                if ($e instanceof TokenProviderException && !$this->ledger->greeted) {
                    throw $e;
                }

                $status = $e instanceof ApiErrorException ? $e->status : 0;
                $retryAfter = $e instanceof ApiErrorException ? $e->retryAfter : null;

                if ($status >= 400 && $status < 500 && $status !== 408 && $status !== 429) {
                    throw $e;
                }

                $wait = $retryAfter === null ? null : Backoff::afterRetryAfter((int) ceil($retryAfter), $this->options->random);
                $cause = $e instanceof TokenProviderException ? 'the token provider failed' : ($status === 0 ? 'no answer' : 'HTTP ' . $status);
                $reason = sprintf('the session could not be opened (%s)', $cause);
                $error  = $e;
            } catch (HandshakeFailed $e) {
                if ($e->status === 403) {
                    throw new StreamException(sprintf('%s: access was refused.', $this->endpoint->value), $this->endpoint, StopReason::AccessRemoved, null, $e);
                }

                // A 401 is an expired ticket: a fresh session gets exactly one more try, a second refusal in a row ends the stream.
                // Any other 4xx but 408 and 429 is a refusal another try cannot change.
                if ($e->status === 401) {
                    ++$unauthorized;
                }

                if ($e->status >= 400 && $e->status < 500 && !in_array($e->status, [408, 429], true) && ($e->status !== 401 || $unauthorized > 1)) {
                    throw new StreamException(sprintf('%s: the WebSocket handshake was refused (HTTP %d).', $this->endpoint->value, $e->status), $this->endpoint, StopReason::Refused, null, $e);
                }

                $retry = in_array($e->status, [401, 429, 503], true) ? $e->retryAfter : null;
                $wait = $retry === null ? null : Backoff::afterRetryAfter($retry, $this->options->random);
                $reason = sprintf('the WebSocket handshake was refused (HTTP %d)', $e->status);
                $error  = $e;
            } catch (ConnectFailed $e) {
                $error = $e;
                // refused, DNS, TLS: back off like any other failure
                $reason = 'the connection failed (refused, DNS or TLS)';
            }

            $this->stopIfFinal($code);

            // idle: connect again while there is something to watch
            if ($code === 4410 && ! $wanted && ! $this->added) {
                $this->ended = true;
                $this->ledger->closed($this->endpoint);

                return;
            }

            if ($connected && $this->clock->now() - $startedAt > $this->options->stableAfter) {
                $attempt = 0;
            }

            if ($this->options->maxAttempts !== null && $attempt >= $this->options->maxAttempts) {
                throw new StreamException(sprintf('%s: gave up after %d attempts.', $this->endpoint->value, $attempt), $this->endpoint, StopReason::GaveUp, $code);
            }

            // Never sooner than a second, even after a clean close or a `reconnect_after_ms` of 0, and never sooner than the exponential
            // back-off of the failures in a row: what the server asked for (`Retry-After`, `goodbye`) can only lengthen it.
            $delay = max(self::MIN_WAIT, $wait ?? 0.0, Backoff::delay($attempt, $this->options->random));
            $emit(Reconnecting::of($this->endpoint, $attempt + 1, $delay, $code, $reason, $error));

            try {
                $this->clock->sleep($delay, $cancel);
            } catch (CancelledException) {
                return;
            }

            ++$attempt;
        }
    }

    private function stopIfFinal(?int $code): void
    {
        $reason = $this->finalReason($code);

        if ($reason !== null) {
            throw new StreamException(sprintf('%s: %s (close code %d).', $this->endpoint->value, $reason[1], (int) $code), $this->endpoint, $reason[0], $code);
        }
    }

    /** @return array{StopReason, string}|null why a close with this code ends the stream */
    private function finalReason(?int $code): ?array
    {
        return match (true) {
            $code === 4403 => [StopReason::AccessRemoved, 'access was removed'],
            $code === 4400 => [StopReason::ProtocolError, 'the server rejected a frame of this client'],
            $code === 4409 && !$this->options->reconnectOnReplaced => [StopReason::Replaced, 'a newer connection replaced this one'],
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $error an `error` frame, which was delivered
     *
     * @throws StreamException when it refused the last subscription of the stream
     */
    private function stopIfNothingIsLeft(array $error): void
    {
        $requestId = Fields::string($error, 'id') ?? '';

        if (!$this->ledger->refusedTheLast($this->endpoint, $requestId)) {
            return;
        }

        // the socket is closed before the stream hears of this, and closing waits
        $this->ledger->over = true;

        $subscription = $this->ledger->subscriptions($this->endpoint)[$requestId]->command($requestId);
        $what = implode(' and ', (array) ($subscription['channels'] ?? []));
        $symbols = (array) ($subscription['symbols'] ?? []);

        throw new StreamException(
            sprintf('%s: the subscription %s (%s%s) was refused with %s: %s No other subscription is live.', $this->endpoint->value, $requestId, $what, $symbols === [] ? '' : ' of ' . implode(', ', $symbols), Fields::string($error, 'code') ?? 'no code', rtrim(Fields::string($error, 'message') ?? 'no message', '.') . '.'),
            $this->endpoint,
            StopReason::SubscriptionRefused,
            requestId: $requestId,
        );
    }

    private function target(StreamingSession $session): StreamingEndpoint
    {
        $endpoints = $session->getEndpoints();
        $target = $this->endpoint === Endpoint::Market ? $endpoints?->getMarket() : $endpoints?->getTrading();

        if ($target === null) {
            $why = $this->endpoint === Endpoint::Market
                ? 'the token lacks the stream:market scope'
                : 'the token lacks the stream:trading scope, or none of its accounts carries orders and positions (a TradersPost Paper account carries quotes only; a broker\'s own paper account streams orders), so poll the REST orders and positions';

            throw new StreamException(sprintf('The session has no %s endpoint: %s.', $this->endpoint->value, $why), $this->endpoint, StopReason::NoScope);
        }

        return $target;
    }

    /**
     * @param \Closure(Message): void $emit
     *
     * @return array{0: ?int, 1: ?float, 2: bool} the close code, how long `goodbye.reconnect_after_ms` asked to wait, and whether a
     *                                          subscription was still live
     */
    private function serve(Connection $connection, Cancellation $outer, \Closure $emit, int $number, ?int $previousCode): array
    {
        $ended = new DeferredCancellation();
        $cancel = new CompositeCancellation($outer, $ended->getCancellation());
        $lastSeen = $this->clock->now();
        $reconnectAfter = null;
        $renewal = null;
        $renewals = 0;
        $delivering = false;
        $this->withdrawn = [];
        $this->written = [];
        $failure = null; // of a command written after a wait: it ends the stream, as one written at once would
        $pacer = $this->pacer = new CommandPacer($connection, $this->clock, $cancel, static function (Throwable $e) use (&$failure, $connection): void {
            $failure = $e;
            $connection->close(1000);
        });

        // A full queue makes `emit` wait for the reader: that time is not the socket being silent.
        $deliver = function (Message $message) use ($emit, &$delivering, &$lastSeen): void {
            $delivering = true;

            try {
                $emit($message);
            } finally {
                $delivering = false;
                $lastSeen = $this->clock->now();
            }
        };

        $schedule = function (string $expiresAt) use ($connection, $pacer, $cancel, &$renewal, &$renewals): void {
            $renewal?->cancel();

            // an empty one would read as now, and renew every ten seconds
            if (trim($expiresAt) === '') {
                return;
            }

            try {
                $expires = (float) (new DateTimeImmutable($expiresAt))->format('U.u');
            } catch (Throwable) {
                return; // no readable expiry: the session ends with 4401 and the loop reconnects
            }

            $left = $expires - $this->clock->now();

            // one that is not ahead says nothing to renew before: the gateway closes at expiry and the loop reconnects
            if ($left <= 0) {
                return;
            }

            $renewal = new DeferredCancellation();
            $stop = new CompositeCancellation($cancel, $renewal->getCancellation());
            // `renewLead` ahead of the end, but never sooner than half the time left or ten seconds from now: a session that lasts
            // less than `renewLead` (or a client clock that runs ahead) must not be renewed in a loop
            $wait = max($left - $this->options->renewLead, $left / 2, self::MIN_RENEW_WAIT);
            $id = 'r' . ++$renewals;

            async(fn () => $this->renew($connection, $pacer, $stop, $wait, $id))->ignore();
        };

        // its own timer: a ping interval longer than the silence timeout must not delay the sight of a dead connection
        async(function () use ($connection, $cancel, &$lastSeen, &$delivering): void {
            try {
                while (true) {
                    $left = $delivering ? $this->options->silenceTimeout : $lastSeen + $this->options->silenceTimeout - $this->clock->now();

                    if ($left <= 0) {
                        $connection->close(1000); // dead: receive() ends and the loop reconnects

                        return;
                    }

                    $this->clock->sleep($left, $cancel);
                }
            } catch (CancelledException) {
                // the connection ended
            }
        })->ignore();

        async(function () use ($connection, $cancel): void {
            try {
                while (true) {
                    $this->clock->sleep($this->options->pingInterval, $cancel);
                    $connection->send('{"op":"ping","id":"p"}');
                }
            } catch (CancelledException) {
                // the connection ended
            }
        })->ignore();

        try {
            // checked before each message: a buffered one is received whatever the cancellation says
            while (!$outer->isRequested() && ($text = $connection->receive($outer)) !== null) {
                $lastSeen = $this->clock->now();
                $data = json_decode($text, true);

                if (!is_array($data) || array_is_list($data)) {
                    continue; // not an object: nothing to read
                }

                /** @var array<string, mixed> $data */
                switch (Fields::string($data, 'type')) {
                    case 'pong':
                        continue 2;

                    case 'reauthorized':
                        $schedule(Fields::string($data, 'expires_at') ?? '');

                        continue 2;

                    case 'hello':
                        $deliver(Connected::of($this->endpoint, $number));

                        if ($number > 1) {
                            $deliver(Reconnected::of($this->endpoint, $number, $previousCode));
                        }

                        // one made from here on sends itself
                        $this->live = $connection;
                        $this->listAccounts(Fields::maps($data, 'accounts'), array_key_exists('accounts', $data));

                        foreach (array_keys($this->ledger->subscriptions($this->endpoint)) as $requestId) {
                            $this->send($requestId);
                        }

                        $schedule(Fields::string($data, 'expires_at') ?? '');

                        break;

                    case 'goodbye':
                        $ms = Fields::int($data, 'reconnect_after_ms');
                        $reconnectAfter = $ms === null ? null : Backoff::afterGoodbye($ms, $this->options->random);

                        break;

                    case 'access.changed':
                        $this->changeAccess(Fields::maps($data, 'added'), Fields::maps($data, 'removed'));

                        break;

                    case 'error':
                        $requestId = Fields::string($data, 'id') ?? '';

                        // refused for the account that was just removed: sent again without it, and that is not news for the reader
                        if (isset($this->narrowed[$requestId]) && Fields::string($data, 'code') === 'not_found') {
                            unset($this->narrowed[$requestId]);
                            $this->send($requestId);

                            continue 2;
                        }

                        break;

                    case 'subscribed':
                        $requestId = Fields::string($data, 'id') ?? '';
                        $subscriptionId = Fields::string($data, 'subscription_id');
                        $this->ledger->accepted($this->endpoint, $requestId, $subscriptionId);
                        unset($this->narrowed[$requestId], $this->lost[$requestId]);

                        if (isset($this->withdrawn[$requestId]) && $subscriptionId !== null) {
                            unset($this->withdrawn[$requestId]);
                            $this->sendUnsubscribe($subscriptionId);
                        }

                        break;

                    case 'unsubscribed':
                        $this->ledger->ended($this->endpoint, Fields::string($data, 'subscription_id') ?? '');

                        break;

                    default:
                        break;
                }

                $deliver(MessageFactory::make($this->endpoint, $data));

                if (Fields::string($data, 'type') === 'error') {
                    $this->stopIfNothingIsLeft($data);
                    $this->forgetLost(Fields::string($data, 'id') ?? '');
                }
            }
        } finally {
            $this->live = null;
            $this->pacer = null;
            $this->added = false;
            $wanted = $this->ledger->isLive($this->endpoint);
            $this->ledger->disconnected($this->endpoint);
            $this->narrowed = [];
            $ended->cancel();
            $renewal?->cancel();
            $connection->close(1000);
        }

        if ($failure !== null) {
            throw $failure;
        }

        return [$connection->closeCode(), $reconnectAfter, $wanted];
    }

    /**
     * The accounts `hello` lists. One listed before and not now was removed while no socket was open to say so: it is dropped from what
     * was sent before. A subscription of such accounts only is sent as it was, so that its refusal tells the caller.
     *
     * @param list<array<string, mixed>> $accounts
     */
    private function listAccounts(array $accounts, bool $said): void
    {
        if (!$said) {
            return;
        }

        $this->listed = [];
        $this->list($accounts);
        $gone = $this->gone($this->everListed);

        foreach ($this->ledger->subscriptions($this->endpoint) as $requestId => $subscription) {
            if (!isset($this->sentOnce[$requestId])) {
                continue;
            }

            $left = $subscription->withoutAccounts($gone);

            if ($left === null) {
                $this->lost[$requestId] = true;
            } else {
                $this->ledger->replace($requestId, $left);
            }
        }
    }

    /**
     * `access.changed`: a removed account leaves what is held, for good (one that comes back is subscribed again by the caller).
     *
     * @param list<array<string, mixed>> $added
     * @param list<array<string, mixed>> $removed
     */
    private function changeAccess(array $added, array $removed): void
    {
        $this->list($added);
        $dropped = [];

        foreach ($removed as $account) {
            $id = Fields::string($account, 'connection_account_id');

            if ($id !== null) {
                $mode = Fields::string($account, 'mode') ?? '';
                $dropped[$id][$mode] = true;
                unset($this->listed[$id][$mode]);
            }
        }

        if ($dropped === []) {
            return;
        }

        $gone = $this->gone($dropped);

        foreach ($this->ledger->subscriptions($this->endpoint) as $requestId => $subscription) {
            $left = $subscription->withoutAccounts($gone);

            if ($left === null) {
                $this->ledger->remove($requestId);
                unset($this->withdrawn[$requestId]);
            } elseif ($left !== $subscription) {
                $this->ledger->replace($requestId, $left);

                // one that still waits is written narrowed
                if (isset($this->written[$requestId]) && $this->ledger->isPending($this->endpoint, $requestId)) {
                    $this->narrowed[$requestId] = true;
                }
            }
        }
    }

    /**
     * Which entries of a filter are gone, of those that `$were` listed or removed. The server narrows by account and mode: an entry that
     * names a mode is gone with that pair, one that names the account alone only when no mode of it is listed.
     *
     * @param array<array-key, array<string, true>> $were
     *
     * @return \Closure(string, ?string): bool
     */
    private function gone(array $were): \Closure
    {
        $listed = $this->listed;

        return static fn (string $id, ?string $mode): bool => $mode === null
            ? isset($were[$id]) && ($listed[$id] ?? []) === []
            : isset($were[$id][$mode]) && !isset($listed[$id][$mode]);
    }

    /** @param list<array<string, mixed>> $accounts */
    private function list(array $accounts): void
    {
        foreach ($accounts as $account) {
            $id = Fields::string($account, 'connection_account_id');

            if ($id !== null) {
                $this->listed[$id][Fields::string($account, 'mode') ?? ''] = true;
                $this->everListed[$id][Fields::string($account, 'mode') ?? ''] = true;
            }
        }
    }

    private function forgetLost(string $requestId): void
    {
        if (isset($this->lost[$requestId])) {
            unset($this->lost[$requestId]);
            $this->ledger->remove($requestId);
        }
    }

    /**
     * Sends `reauthorize` with the ticket of a new session after `$wait` seconds. A session call that fails keeps the socket: it is tried
     * again later (30 s, doubling to 5 minutes, or what `Retry-After` asks, an hour at most), unless no other try can change the answer,
     * when the session runs out and the reconnect meets it.
     */
    private function renew(Connection $connection, CommandPacer $pacer, Cancellation $stop, float $wait, string $id): void
    {
        $retry = self::RENEW_RETRY;

        try {
            while (true) {
                $this->clock->sleep($wait, $stop);

                try {
                    $ticket = $this->target(($this->openSession)($stop))->getTicket();

                    break;
                } catch (CancelledException $e) {
                    throw $e;
                } catch (StreamException) {
                    return; // the session has no such endpoint any more
                } catch (Throwable $e) {
                    $status = $e instanceof ApiErrorException ? $e->status : 0;

                    if ($status >= 400 && $status < 500 && $status !== 408 && $status !== 429) {
                        return;
                    }

                    $asked = $e instanceof ApiErrorException ? min((float) $e->retryAfter, (float) Backoff::LONGEST_RETRY_AFTER) : 0.0;
                    $wait = max($retry, $asked);
                    $retry = min($retry * 2, self::MAX_RENEW_RETRY);
                }
            }

            if (!$connection->isClosed() && $ticket !== null) {
                $text = json_encode(['op' => 'reauthorize', 'id' => $id, 'ticket' => $ticket], JSON_THROW_ON_ERROR);
                $hidden = Hidden::of($text); // it holds the ticket, and may wait
                $pacer->send(static fn (): string => (string) $hidden->reveal(), true);
            }
        } catch (CancelledException) {
            // renewed already, or the connection ended
        }
    }
}
