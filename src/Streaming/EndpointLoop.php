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
use TradersPost\Model\StreamingEndpoint;
use TradersPost\Model\StreamingSession;
use TradersPost\Streaming\Message\Fields;
use TradersPost\Streaming\Message\Message;
use TradersPost\Streaming\Message\MessageFactory;
use TradersPost\Streaming\Message\Closed;
use TradersPost\Streaming\Message\Connected;
use TradersPost\Streaming\Message\Connecting;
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

    /**
     * @param \Closure(?Cancellation): StreamingSession $openSession `POST /v1/streaming/sessions`
     * @param list<Subscription>           $subscriptions sent after every `hello`: a subscription belongs to the connection that made it
     */
    public function __construct(
        private readonly Endpoint $endpoint,
        private readonly \Closure $openSession,
        private readonly array $subscriptions,
        private readonly Connector $connector,
        private readonly Clock $clock,
        private readonly StreamOptions $options,
        private readonly SubscriptionLedger $ledger,
    ) {
    }

    /**
     * Returns when cancelled, or when the server closed the endpoint as idle (4410).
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
        $greeted = false; // some connection has said `hello`
        $emit = static function (Message $m) use ($emitted, &$unauthorized, &$greeted): void {
            if ($m instanceof Connected) {
                $greeted = true;
                $unauthorized = 0; // the connection reached `hello`
            }

            $emitted($m);
        };

        while (!$cancel->isRequested()) {
            $startedAt = $this->clock->now();
            $connected = false;
            $code = null;
            $wait = null;
            $reason = 'closed';

            $error = null;

            try {
                $emit(Connecting::of($this->endpoint, $attempt + 1));
                $session = ($this->openSession)($cancel);
                $target = $this->target($session);
                $connection = $this->connector->connect($this->options->endpointUrl((string) $target->getUrl()), (string) $target->getTicket(), (string) $session->getSubprotocol(), $cancel);
                $connected = true;
                ++$connections;
                [$code, $wait] = $this->serve($connection, $cancel, $emit, $connections, $previousCode);
                $previousCode = $code;
                $emit(Closed::of($this->endpoint, $code));
                $reason = $code === null ? 'the connection ended without a close code' : sprintf('closed (%d)', $code);
            } catch (CancelledException) {
                return;
            } catch (TradersPostException $e) {
                // a provider that fails a stream that never connected ends it: once connected it is retried, like any other failure to connect
                if ($e instanceof TokenProviderException && !$greeted) {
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

                $retry = in_array($e->status, [429, 503], true) ? $e->retryAfter : null;
                $wait = $retry === null ? null : Backoff::afterRetryAfter($retry, $this->options->random);
                $reason = sprintf('the WebSocket handshake was refused (HTTP %d)', $e->status);
                $error  = $e;
            } catch (ConnectFailed $e) {
                $error = $e;
                // refused, DNS, TLS: back off like any other failure
                $reason = 'the connection failed (refused, DNS or TLS)';
            }

            $this->stopIfFinal($code);

            if ($code === 4410) {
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
        $reason = match (true) {
            $code === 4403 => [StopReason::AccessRemoved, 'access was removed'],
            $code === 4400 => [StopReason::ProtocolError, 'the server rejected a frame of this client'],
            $code === 4409 && !$this->options->reconnectOnReplaced => [StopReason::Replaced, 'a newer connection replaced this one'],
            default => null,
        };

        if ($reason !== null) {
            throw new StreamException(sprintf('%s: %s (close code %d).', $this->endpoint->value, $reason[1], (int) $code), $this->endpoint, $reason[0], $code);
        }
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

        $subscription = $this->subscriptions[(int) substr($requestId, 1) - 1]->command($requestId);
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
     * @return array{0: ?int, 1: ?float} the close code, and how long `goodbye.reconnect_after_ms` asked to wait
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

        $schedule = function (string $expiresAt) use ($connection, $cancel, &$renewal, &$renewals): void {
            $renewal?->cancel();

            try {
                $expires = (float) (new DateTimeImmutable($expiresAt))->format('U.u');
            } catch (Throwable) {
                return; // no readable expiry: the session ends with 4401 and the loop reconnects
            }

            $renewal = new DeferredCancellation();
            $stop = new CompositeCancellation($cancel, $renewal->getCancellation());
            // `renewLead` ahead of the end, but never sooner than half the time left or ten seconds from now: a session that lasts
            // less than `renewLead` (or a client clock that runs ahead) must not be renewed in a loop
            $left = $expires - $this->clock->now();
            $wait = max($left - $this->options->renewLead, $left / 2, self::MIN_RENEW_WAIT);
            $id = 'r' . ++$renewals;

            async(fn () => $this->renew($connection, $stop, $wait, $id))->ignore();
        };

        async(function () use ($connection, $cancel, &$lastSeen, &$delivering): void {
            try {
                while (true) {
                    $this->clock->sleep($this->options->pingInterval, $cancel);

                    if (!$delivering && $this->clock->now() - $lastSeen > $this->options->silenceTimeout) {
                        $connection->close(1000); // dead: receive() ends and the loop reconnects

                        return;
                    }

                    $connection->send('{"op":"ping","id":"p"}');
                }
            } catch (CancelledException) {
                // the connection ended
            }
        })->ignore();

        try {
            while (($text = $connection->receive($outer)) !== null) {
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

                        foreach ($this->subscriptions as $index => $subscription) {
                            $connection->send(json_encode($subscription->command('s' . ($index + 1)), JSON_THROW_ON_ERROR));
                        }

                        $schedule(Fields::string($data, 'expires_at') ?? '');

                        break;

                    case 'goodbye':
                        $ms = Fields::int($data, 'reconnect_after_ms');
                        $reconnectAfter = $ms === null ? null : Backoff::afterGoodbye($ms, $this->options->random);

                        break;

                    case 'subscribed':
                        $this->ledger->accepted($this->endpoint, Fields::string($data, 'id') ?? '', Fields::string($data, 'subscription_id'));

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
                }
            }
        } finally {
            $this->ledger->disconnected($this->endpoint);
            $ended->cancel();
            $renewal?->cancel();
            $connection->close(1000);
        }

        return [$connection->closeCode(), $reconnectAfter];
    }

    /**
     * Sends `reauthorize` with the ticket of a new session after `$wait` seconds. A session call that fails keeps the socket: it is tried
     * again later (30 s, doubling to 5 minutes, or what `Retry-After` asks, an hour at most), unless no other try can change the answer,
     * when the session runs out and the reconnect meets it.
     */
    private function renew(Connection $connection, Cancellation $stop, float $wait, string $id): void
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
                $connection->send(json_encode(['op' => 'reauthorize', 'id' => $id, 'ticket' => $ticket], JSON_THROW_ON_ERROR));
            }
        } catch (CancelledException) {
            // renewed already, or the connection ended
        }
    }
}
