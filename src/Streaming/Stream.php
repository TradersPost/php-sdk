<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Amp\Pipeline\DisposedException;
use Amp\Pipeline\Queue;
use IteratorAggregate;
use LogicException;
use Throwable;
use TradersPost\Client;
use TradersPost\ClientInterface;
use TradersPost\Model\StreamingSession;
use TradersPost\Streaming\Message\Message;

use function Amp\async;

/**
 * Real-time quotes, orders and positions: one WebSocket on each endpoint your subscriptions need, kept open for as long as you read.
 *
 * ```php
 * $stream = Stream::open($client, [Subscription::quotes(['AAPL']), Subscription::trade()]);
 * foreach ($stream as $message) { ... }   // Message objects; a Quote, an OrderEvent, a Snapshot ...
 * ```
 *
 * It runs on the Revolt event loop (amphp), so the loop is a plain `foreach` in a script run from the command line. It is not for PHP-FPM or
 * other request-per-process runtimes. A stream is read once: build another to read again.
 *
 * What it does for you: a new session for every connection (a ticket works once), `hello` before the first command, your subscriptions sent
 * again after every reconnect (`subscribe()` and `unsubscribe()` change them while it runs), a `ping` every 20 seconds and a reconnect after 60 seconds of silence, the session renewed before it ends
 * without dropping the socket, and reconnects with a back-off that honours `goodbye.reconnect_after_ms` and `Retry-After`, an idle
 * close (4410) included while a subscription is live; an endpoint with none ends there. It throws `StreamException` where reconnecting would be wrong (4403 access removed, 4400 protocol
 * error, 4409 replaced), and where the server refused a subscription and no other one is left (`StopReason::SubscriptionRefused`).
 *
 * Backpressure: a bounded queue holds `StreamOptions::$queueSize` messages. When your loop is slower than the socket, the queue fills, the
 * socket stops being read, and the server cuts a consumer that stays behind (close code 4509): the stream reconnects and a `Reconnected`
 * message tells you to replace what you hold with the snapshots that follow. Nothing is dropped silently.
 *
 * @implements IteratorAggregate<int, Message>
 */
final class Stream implements IteratorAggregate
{
    private readonly SubscriptionLedger $ledger;

    /** @var list<Endpoint> the endpoints of the subscriptions the stream was opened with */
    private readonly array $opened;

    /** @var array<string, EndpointLoop> by endpoint, once the stream is read */
    private array $loops = [];

    /** @var (\Closure(Endpoint): void)|null runs the loop of an endpoint, while the stream is read */
    private ?\Closure $start = null;

    private int $running = 0;

    private readonly DeferredCancellation $stopper;

    private bool $started = false;

    /** Whether `stop()` was called: an end of its own, unlike an endpoint that fails, whose earlier messages are delivered first. */
    private bool $stopped = false;

    /**
     * Prefer `Stream::open()`.
     *
     * @param \Closure(?Cancellation): StreamingSession $openSession how a session is opened, once for every connection and renewal; it must not block the event loop
     * @param list<Subscription>           $subscriptions
     *
     * @throws StreamingDependencyException when amphp is not installed
     */
    public function __construct(
        private readonly \Closure $openSession,
        array $subscriptions,
        private readonly StreamOptions $options = new StreamOptions(),
        private readonly ?Connector $connector = null,
        private readonly ?Clock $clock = null,
    ) {
        if ($connector === null) {
            Dependencies::require();
        } else {
            Dependencies::require(\Amp\Future::class, 'amphp/amp');
        }

        if ($subscriptions === []) {
            throw new \TradersPost\Exception\InvalidArgumentException('Give at least one subscription.');
        }

        $this->ledger = new SubscriptionLedger();

        foreach ($subscriptions as $subscription) {
            $this->ledger->add($subscription);
        }

        $this->opened = $this->ledger->endpoints();
        $this->stopper = new DeferredCancellation();
    }

    /**
     * A stream on the sessions of `$client`, which keeps its base URL and token.
     *
     * @param list<Subscription> $subscriptions
     * @param Connector|null     $connector     the WebSocket library; amphp/websocket-client by default
     * @param HttpClient|null    $httpClient    an `Amp\Http\Client\HttpClient` for the session calls and, with the default connector, for the WebSocket upgrade (proxy, private CA ...); the default one otherwise
     *
     * @throws StreamingDependencyException when `composer require amphp/websocket-client` has not been run
     */
    public static function open(ClientInterface $client, array $subscriptions, ?StreamOptions $options = null, ?Connector $connector = null, ?Clock $clock = null, ?HttpClient $httpClient = null): self
    {
        if ($client instanceof Client) {
            $options = ($options ?? new StreamOptions())->withDefaultGateway($client->streamingSession()->gatewayUrl);
            $caFile = $client->streamingSession()->caFile;
            // the opener makes its own client for a `caFile`, so it is told only of one you gave
            $opener = new SessionOpener($client->streamingSession(), $httpClient);
            $httpClient ??= $caFile === null ? null : AmpTls::trusting($caFile);
            $openSession = static fn (?Cancellation $cancellation = null): StreamingSession => $opener->open($cancellation);
        } else {
            // a test double of the client: its own `streaming()->open()` is all there is
            $openSession = static fn (?Cancellation $cancellation = null): StreamingSession => $client->streaming()->open();
        }

        return new self(
            $openSession,
            $subscriptions,
            $options ?? new StreamOptions(),
            $connector ?? new AmpConnector(httpClient: $httpClient),
            $clock,
        );
    }

    /**
     * Read the stream until it ends: `stop()`, a cancellation, an idle close on every endpoint with nothing subscribed, or an exception.
     *
     * @param Cancellation|null $cancellation for a signal handler (`new \Amp\DeferredCancellation()` and `EventLoop::onSignal`)
     *
     * @return \Generator<int, Message>
     *
     * @throws StreamException      an endpoint cannot be reconnected (the messages read before it are delivered first)
     * @throws \TradersPost\Exception\TradersPostException a session cannot be opened and a retry would not help (bad token, no scope, streaming not enabled)
     */
    public function messages(?Cancellation $cancellation = null): \Generator
    {
        if ($this->started) {
            throw new LogicException('A stream is read once: build another.');
        }

        $this->started = true;
        $cancel = $cancellation === null ? $this->stopper->getCancellation() : new CompositeCancellation($cancellation, $this->stopper->getCancellation());
        /** @var Queue<Message> $queue */
        $queue = new Queue($this->options->queueSize);
        $iterator = $queue->iterate();
        $connector = $this->connector ?? new AmpConnector();
        $clock = $this->clock ?? new SystemClock();

        // A full queue makes the loop wait for the reader, but never past the end of the stream: the socket is closed however slow it is.
        $emit = static function (Message $message) use ($queue, $cancel): void {
            try {
                if (!$queue->isComplete()) {
                    $pushed = $queue->pushAsync($message);
                    $pushed->ignore();
                    $pushed->await($cancel);
                }
            } catch (DisposedException) {
                // the reader is gone: the loop is being cancelled
            } catch (CancelledException) {
                // the stream is ending: the message stays queued, and nothing more is read
            }
        };

        // The session of a call holds a ticket for each endpoint: the first connection of every endpoint takes it from one shared call, so
        // a stream on both endpoints opens one session, not two. Every later connection and every renewal opens its own.
        $first = null;
        // awaited with the cancellation too: a token provider that waits takes none, and `stop()` must not wait for it
        $shared = function (Cancellation $cancel) use (&$first): StreamingSession {
            if ($first === null) {
                $first = async(fn (): StreamingSession => ($this->openSession)($cancel));
                $first->ignore();
            }

            return $first->await($cancel);
        };

        $endpoints = $this->ledger->endpoints();
        $share = count($endpoints) > 1;

        $this->start = function (Endpoint $endpoint) use ($cancel, $emit, $queue, $connector, $clock, $shared, &$share): void {
            $fresh = new \stdClass(); // this endpoint's own flag: whether its first connection still takes the shared session
            $fresh->first = $share;
            $open = function (?Cancellation $c = null) use ($fresh, $shared, $cancel): StreamingSession {
                if ($fresh->first) {
                    $fresh->first = false;

                    return $shared($cancel);
                }

                if ($c === null) {
                    return ($this->openSession)();
                }

                $session = async(fn (): StreamingSession => ($this->openSession)($c));
                $session->ignore();

                return $session->await($c);
            };
            $loop = $this->loops[$endpoint->value] = new EndpointLoop($endpoint, $open, $connector, $clock, $this->options, $this->ledger, !in_array($endpoint, $this->opened, true));
            ++$this->running;

            async(function () use ($loop, $cancel, $emit, $queue): void {
                try {
                    $loop->run($cancel, $emit);
                } catch (Throwable $e) {
                    if (!$queue->isComplete()) {
                        $queue->error($e);
                    }

                    $this->stopper->cancel(); // the other endpoints end with it
                } finally {
                    if (--$this->running === 0 && !$queue->isComplete()) {
                        $queue->complete();
                    }
                }
            })->ignore();
        };

        foreach ($endpoints as $endpoint) {
            ($this->start)($endpoint);
        }

        $share = false;

        // every subscription was ended before the stream was read
        if ($endpoints === []) {
            $queue->complete();
        }

        try {
            // `stop()` and a cancellation end the iteration at once, a backlog or not
            while (!$this->stopped && !$cancellation?->isRequested() && $iterator->continue($cancellation) && !$this->stopped) {
                yield $iterator->getValue();
            }
        } catch (CancelledException) {
            // cancelled by the caller: end the iteration
        } finally {
            $this->stopper->cancel();
            $iterator->dispose();
        }
    }

    /**
     * Add a subscription, before the stream is read or while it runs: it is sent on the live socket, or once its endpoint connects, and
     * again after every reconnect. An endpoint the stream does not have yet, or one that ended as idle, is connected.
     *
     * @return string the request id, which `Subscribed` and `ErrorMessage` carry and `unsubscribe()` takes
     *
     * @throws LogicException when the stream has ended: build another
     */
    public function subscribe(Subscription $subscription): string
    {
        if ($this->stopper->getCancellation()->isRequested() || $this->ledger->over || ($this->started && $this->running === 0)) {
            throw new LogicException('The stream has ended: build another.');
        }

        $requestId = $this->ledger->add($subscription);

        if ($this->start !== null) {
            $loop = $this->loops[$subscription->endpoint->value] ?? null;

            if ($loop === null || $loop->hasEnded()) {
                ($this->start)($subscription->endpoint);
            } else {
                $loop->subscribed($requestId);
            }
        }

        return $requestId;
    }

    /**
     * End a subscription: the server is told, and it is not sent again. The ones the stream was opened with are `s1`, `s2` ... in their order.
     *
     * @return bool false when the id names no subscription of the stream
     */
    public function unsubscribe(string $requestId): bool
    {
        $removed = $this->ledger->remove($requestId);

        if ($removed === null) {
            return false;
        }

        [$endpoint, $subscriptionId, $pending] = $removed;
        ($this->loops[$endpoint->value] ?? null)?->unsubscribed($requestId, $subscriptionId, $pending);

        return true;
    }

    /** @return \Generator<int, Message> */
    public function getIterator(): \Generator
    {
        return $this->messages();
    }

    /**
     * End the stream: the sockets are closed (code 1000) and the iteration ends after the message in hand. What still waits to be read,
     * up to `queueSize` messages, is dropped. Safe to call twice.
     */
    public function stop(): void
    {
        $this->stopped = true;
        $this->stopper->cancel();
    }
}
