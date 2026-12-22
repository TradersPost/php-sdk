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
 * again after every reconnect, a `ping` every 20 seconds and a reconnect after 60 seconds of silence, the session renewed before it ends
 * without dropping the socket, and reconnects with a back-off that honours `goodbye.reconnect_after_ms` and `Retry-After`. It ends
 * the iteration on an idle close (4410), and throws `StreamException` where reconnecting would be wrong (4403 access removed, 4400 protocol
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
    /** @var array<string, list<Subscription>> the subscriptions of each endpoint */
    private array $byEndpoint = [];

    private readonly DeferredCancellation $stopper;

    private bool $started = false;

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
            throw new \InvalidArgumentException('Give at least one subscription.');
        }

        foreach ($subscriptions as $subscription) {
            $this->byEndpoint[$subscription->endpoint->value][] = $subscription;
        }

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
            $httpClient ??= $caFile === null ? null : AmpTls::trusting($caFile);
            $opener = new SessionOpener($client->streamingSession(), $httpClient);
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
     * Read the stream until it ends: `stop()`, a cancellation, an idle close on every endpoint, or an exception.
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
        $running = count($this->byEndpoint);
        $connector = $this->connector ?? new AmpConnector();
        $clock = $this->clock ?? new SystemClock();

        $emit = static function (Message $message) use ($queue): void {
            try {
                if (!$queue->isComplete()) {
                    $queue->push($message);
                }
            } catch (DisposedException) {
                // the reader is gone: the loop is being cancelled
            }
        };

        // The session of a call holds a ticket for each endpoint: the first connection of every endpoint takes it from one shared call, so
        // a stream on both endpoints opens one session, not two. Every later connection and every renewal opens its own.
        $first = null;
        $shared = function (Cancellation $cancel) use (&$first): StreamingSession {
            return ($first ??= async(fn (): StreamingSession => ($this->openSession)($cancel)))->await();
        };

        $ledger = new SubscriptionLedger();

        foreach ($this->byEndpoint as $name => $subscriptions) {
            $ledger->add(Endpoint::from($name), array_map(static fn (int $index): string => 's' . ($index + 1), array_keys($subscriptions)));
        }

        foreach ($this->byEndpoint as $name => $subscriptions) {
            $fresh = new \stdClass(); // this endpoint's own flag: whether its first connection still takes the shared session
            $fresh->first = count($this->byEndpoint) > 1;
            $open = function (?Cancellation $c = null) use ($fresh, $shared, $cancel): StreamingSession {
                if ($fresh->first) {
                    $fresh->first = false;

                    return $shared($cancel);
                }

                return ($this->openSession)($c);
            };
            $loop = new EndpointLoop(Endpoint::from($name), $open, $subscriptions, $connector, $clock, $this->options, $ledger);

            async(function () use ($loop, $cancel, $emit, $queue, &$running): void {
                try {
                    $loop->run($cancel, $emit);
                } catch (Throwable $e) {
                    if (!$queue->isComplete()) {
                        $queue->error($e);
                    }

                    $this->stopper->cancel(); // the other endpoints end with it
                } finally {
                    if (--$running === 0 && !$queue->isComplete()) {
                        $queue->complete();
                    }
                }
            })->ignore();
        }

        try {
            while ($iterator->continue($cancellation)) {
                yield $iterator->getValue();
            }
        } catch (CancelledException) {
            // cancelled by the caller: end the iteration
        } finally {
            $this->stopper->cancel();
            $iterator->dispose();
        }
    }

    /** @return \Generator<int, Message> */
    public function getIterator(): \Generator
    {
        return $this->messages();
    }

    /** End the stream: the sockets are closed (code 1000) and the iteration finishes after the messages already queued. Safe to call twice. */
    public function stop(): void
    {
        $this->stopper->cancel();
    }
}
