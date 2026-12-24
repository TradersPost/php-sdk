<?php

declare(strict_types=1);

namespace TradersPost\Tests\Streaming;

use PHPUnit\Framework\Attributes\DataProvider;
use Amp\DeferredCancellation;
use TradersPost\Exception\TradersPostException;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Throwable;
use TradersPost\Exception\TokenProviderException;
use TradersPost\Exception\AuthenticationException;
use TradersPost\Exception\RateLimitException;
use TradersPost\Exception\ServerException;
use TradersPost\Model\StreamChannel;
use TradersPost\Model\StreamingSession;
use TradersPost\ObjectSerializer;
use TradersPost\Streaming\ConnectFailed;
use TradersPost\Streaming\Dependencies;
use TradersPost\Streaming\Endpoint;
use TradersPost\Streaming\HandshakeFailed;
use TradersPost\Streaming\Message\ErrorMessage;
use TradersPost\Streaming\Message\Goodbye;
use TradersPost\Streaming\Message\Hello;
use TradersPost\Streaming\Message\Message;
use TradersPost\Streaming\Message\OrderEvent;
use TradersPost\Streaming\Message\PositionEvent;
use TradersPost\Streaming\Message\Quote;
use TradersPost\Streaming\Message\Snapshot;
use TradersPost\Streaming\Message\Closed;
use TradersPost\Streaming\Message\Connected;
use TradersPost\Streaming\Message\Connecting;
use TradersPost\Streaming\Message\Reconnected;
use TradersPost\Streaming\Message\Reconnecting;
use TradersPost\Streaming\Message\StateMessage;
use TradersPost\Streaming\Message\Subscribed;
use TradersPost\Streaming\Message\Unknown;
use TradersPost\Streaming\StopReason;
use TradersPost\Streaming\Stream;
use TradersPost\Streaming\StreamException;
use TradersPost\Streaming\StreamingDependencyException;
use TradersPost\Streaming\StreamOptions;
use TradersPost\Streaming\Subscription;
use TradersPost\Streaming\SystemClock;

use function Amp\delay;

/** The stream against an in-memory gateway and a virtual clock: no network and no waiting. */
final class StreamTest extends TestCase
{
    use LoopGuards;

    private int $sessions = 0;

    private FakeClock $clock;

    private int $loopCallbacks = 0;

    protected function setUp(): void
    {
        $this->sessions = 0;
        $this->clock = new FakeClock();
        $this->loopCallbacks = count(EventLoop::getIdentifiers());
    }

    /** A stopped stream leaves nothing behind in the event loop: no timer, reader or fiber that would run into the next test (or, in production, keep the process busy). */
    protected function tearDown(): void
    {
        $this->cancelGuards();
        $this->waitForTheStoppedStream();

        self::assertLessThanOrEqual($this->loopCallbacks, count(EventLoop::getIdentifiers()), 'the stream left callbacks in the event loop');
    }

    /**
     * The fibers of a stopped stream finish their last turns: this returns once the loop has stayed free of their callbacks for some turns, and
     * after a second at the latest, for the assertion of `tearDown` to report what is left.
     */
    private function waitForTheStoppedStream(): void
    {
        $deadline = microtime(true) + 1.0;

        for ($quiet = 0; $quiet < 5 && microtime(true) < $deadline;) {
            delay(0.001);
            $quiet = count(EventLoop::getIdentifiers()) <= $this->loopCallbacks ? $quiet + 1 : 0;
        }
    }

    public function testHandshakeOffersTheSubprotocolAndTicketThenSubscribesAfterHello(): void
    {
        $connector = new FakeConnector($this->gateway());
        $stream = $this->stream([Subscription::quotes(['AAPL', 'MSFT'], minIntervalMs: 250)], $connector);

        $got = self::server($this->read($stream, static fn (Message $m): bool => $m instanceof Subscribed));

        self::assertSame(['url' => 'wss://stream.test/market', 'ticket' => 'SECRET-1', 'subprotocol' => 'traderspost.v1'], $connector->calls[0]);
        self::assertInstanceOf(Hello::class, $got[0]);
        self::assertSame(Endpoint::Market, $got[0]->endpoint);
        self::assertSame('ses_fake', $got[0]->sessionId());
        self::assertSame(25000, $got[0]->heartbeatIntervalMs());
        self::assertSame(
            ['id' => 's1', 'op' => 'subscribe', 'channels' => ['quotes'], 'symbols' => ['AAPL', 'MSFT'], 'accounts' => 'all', 'min_interval_ms' => 250],
            $connector->connections[0]->sent[0],
        );
        self::assertSame('s1', $got[1] instanceof Subscribed ? $got[1]->requestId() : null);
    }

    public function testQuotesAreTypedAndDecimalsStayStrings(): void
    {
        $gateway = $this->gateway(static function (array $op, FakeConnection $c): void {
            if ($op['op'] === 'subscribe') {
                $c->serverSend(['type' => 'quote', 'subscriptions' => ['sub_0'], 'source' => ['connection_account_id' => 'acc'], 'data' => ['symbol' => 'AAPL', 'bid' => '190.10', 'ask' => '190.12', 'last' => '190.1100', 'mark' => null, 'status' => 'realtime', 'future_field' => 1], 'ts' => '2026-01-02T15:04:06Z']);
            }
        });
        $got = $this->read($this->stream([Subscription::quotes(['AAPL'])], new FakeConnector($gateway)), static fn (Message $m): bool => $m instanceof Quote);

        $quote = end($got);
        self::assertInstanceOf(Quote::class, $quote);
        self::assertSame('AAPL', $quote->symbol());
        self::assertSame('190.1100', $quote->last());
        self::assertSame('190.10', $quote->bid());
        self::assertNull($quote->mark());
        self::assertSame('realtime', $quote->status());
        self::assertSame(['sub_0'], $quote->subscriptions());
        self::assertSame('2026-01-02T15:04:06Z', $quote->ts());
        self::assertSame(1, $quote->data()['future_field']);
    }

    public function testTheFramesOfTheRealGatewayArriveTypedThroughAStream(): void
    {
        // A stream of one endpoint carries that endpoint's frames: the trading ones here (the quotes of the market endpoint are coalesced by a slow reader).
        $entries = array_values(array_filter(TypedMessageTest::sharedFrames(), static fn (array $e): bool => $e['endpoint'] === 'trading'));
        $replayed = false;
        $connector = new FakeConnector($this->gateway(static function (array $op, FakeConnection $c) use ($entries, &$replayed): void {
            // Once: the recorded frames include a `hello`, and the stream subscribes after every hello, so answering each subscribe with the frames again never ends.
            if ($op['op'] === 'subscribe' && !$replayed) {
                $replayed = true;

                foreach ($entries as $entry) {
                    $c->serverSend($entry['frame']);
                }
            }
        }));

        $got = $this->read($this->stream([Subscription::orders()], $connector), static fn (Message $m, array $all): bool => count(self::server($all)) === count($entries) + 2);
        $messages = array_slice(self::server($got), 2); // the hello and the answer of the gateway of the test come first

        self::assertCount(count($entries), $messages);

        foreach ($entries as $i => $entry) {
            $expect = $entry['expect'];
            ksort($expect);
            self::assertSame($expect, TypedMessageTest::factsOf($messages[$i]), $entry['name']);
        }
    }

    public function testAReconnectOpensANewSessionSubscribesAgainAndSaysSo(): void
    {
        $connector = new FakeConnector($this->gateway(static function (array $op, FakeConnection $c, int $i): void {
            if ($op['op'] === 'subscribe' && $i === 0) {
                $c->serverClose(4500);
            }
        }));
        $stream = $this->stream([Subscription::quotes(['AAPL'])], $connector);

        $got = $this->read($stream, static fn (Message $m, array $all): bool => count(array_filter($all, static fn (Message $x): bool => $x instanceof Subscribed)) === 2);

        self::assertSame(['SECRET-1', 'SECRET-2'], array_column($connector->calls, 'ticket'));
        self::assertSame(2, $this->sessions);
        self::assertSame('subscribe', $connector->connections[1]->sent[0]['op']);
        $reconnected = array_values(array_filter($got, static fn (Message $m): bool => $m instanceof Reconnected));
        self::assertCount(1, $reconnected);
        self::assertSame(2, $reconnected[0]->connection());
        self::assertSame(4500, $reconnected[0]->previousCloseCode());
        self::assertSame([1.0], $this->clock->backoffs());
    }

    public function testItPingsWithAnIdEveryInterval(): void
    {
        $pings = 0;
        $connector = new FakeConnector($this->gateway(static function (array $op, FakeConnection $c) use (&$pings): void {
            if ($op['op'] === 'ping' && ++$pings === 3) {
                $c->serverSend(['type' => 'quote', 'data' => ['symbol' => 'X']]);
            }
        }));

        $this->read($this->stream([Subscription::quotes(['AAPL'])], $connector), static fn (Message $m): bool => $m instanceof Quote);

        $pingCommands = array_values(array_filter($connector->connections[0]->sent, static fn (array $c): bool => $c['op'] === 'ping'));
        self::assertCount(3, $pingCommands);
        self::assertSame('p', $pingCommands[0]['id']);
    }

    public function testSilenceForTheTimeoutReplacesTheConnection(): void
    {
        $connector = new FakeConnector($this->gateway(pong: false));
        $stream = $this->stream([Subscription::quotes(['AAPL'])], $connector, ['silenceTimeout' => 20.0]);

        $got = $this->read($stream, static fn (Message $m): bool => $m instanceof Reconnected);

        self::assertCount(2, $connector->calls);
        self::assertInstanceOf(Reconnected::class, end($got));
    }

    public function testTheSessionIsRenewedBeforeItEndsWithTheEndpointsOwnTicket(): void
    {
        $connector = new FakeConnector($this->gateway(static function (array $op, FakeConnection $c): void {
            if ($op['op'] === 'reauthorize') {
                $c->serverSend(['type' => 'quote', 'data' => ['symbol' => 'RENEWED']]);
            }
        }, expiresIn: 300.0));
        $stream = $this->stream([Subscription::quotes(['AAPL'])], $connector, ['renewLead' => 180.0]);

        $this->read($stream, static fn (Message $m): bool => $m instanceof Quote);

        $renewal = array_values(array_filter($connector->connections[0]->sent, static fn (array $c): bool => $c['op'] === 'reauthorize'));
        self::assertCount(1, $renewal);
        self::assertSame('SECRET-2', $renewal[0]['ticket'], 'a new session, so a new ticket');
        self::assertCount(1, $connector->calls, 'renewed without dropping the socket');
    }

    /** @return iterable<string, array{Throwable, float}> */
    public static function transientRenewalFailures(): iterable
    {
        yield '503' => [new ServerException('down', 503), 30.0];
        yield '429 with Retry-After' => [new RateLimitException('slow', 429, retryAfter: 100.0), 100.0];
    }

    #[DataProvider('transientRenewalFailures')]
    public function testAFailedRenewalKeepsTheSocketAndIsRepeatedLater(Throwable $failure, float $wait): void
    {
        $connector = new FakeConnector($this->gateway(static function (array $op, FakeConnection $c): void {
            if ($op['op'] === 'reauthorize') {
                $c->serverSend(['type' => 'quote', 'data' => ['symbol' => 'RENEWED']]);
            }
        }, expiresIn: 300.0));
        $stream = new Stream(
            function () use ($failure): StreamingSession {
                if (++$this->sessions === 2) {
                    throw $failure;
                }

                return $this->session($this->sessions);
            },
            [Subscription::quotes(['AAPL'])],
            $this->options(['renewLead' => 180.0]),
            $connector,
            $this->clock,
        );

        $this->read($stream, static fn (Message $m): bool => $m instanceof Quote);

        self::assertSame(3, $this->sessions);
        self::assertCount(1, $connector->calls, 'the socket is kept');
        self::assertContains($wait, $this->clock->sleeps);
    }

    public function testARenewalThatCannotWorkIsNotRepeatedAndKeepsTheSocket(): void
    {
        $pings = 0;
        $connector = new FakeConnector($this->gateway(static function (array $op, FakeConnection $c) use (&$pings): void {
            if ($op['op'] === 'ping' && ++$pings === 100) {
                $c->serverSend(['type' => 'quote', 'data' => ['symbol' => 'LATER']]);
            }
        }, expiresIn: 300.0));
        $stream = new Stream(
            function (): StreamingSession {
                if (++$this->sessions > 1) {
                    throw new AuthenticationException('revoked', 401);
                }

                return $this->session($this->sessions);
            },
            [Subscription::quotes(['AAPL'])],
            $this->options(['renewLead' => 180.0]),
            $connector,
            $this->clock,
        );

        $this->read($stream, static fn (Message $m): bool => $m instanceof Quote);

        self::assertSame(2, $this->sessions);
        self::assertCount(1, $connector->calls);
    }

    /** @return iterable<string, array{int, StopReason}> */
    public static function finalCloseCodes(): iterable
    {
        yield 'access removed' => [4403, StopReason::AccessRemoved];
        yield 'protocol error' => [4400, StopReason::ProtocolError];
        yield 'replaced' => [4409, StopReason::Replaced];
    }

    #[DataProvider('finalCloseCodes')]
    public function testSomeCloseCodesAreSurfacedAndNotRetried(int $code, StopReason $reason): void
    {
        $connector = new FakeConnector($this->gateway(static function (array $op, FakeConnection $c) use ($code): void {
            if ($op['op'] === 'subscribe') {
                $c->serverSend(['type' => 'goodbye', 'reason' => $code === 4409 ? 'replaced' : 'access_removed']);
                $c->serverClose($code);
            }
        }));
        $stream = $this->stream([Subscription::quotes(['AAPL'])], $connector);
        $seen = [];

        try {
            foreach ($stream as $message) {
                $seen[] = $message;
            }
            self::fail('The iteration should have thrown.');
        } catch (StreamException $e) {
            self::assertSame($reason, $e->reason);
            self::assertSame($code, $e->closeCode);
            self::assertSame(Endpoint::Market, $e->endpoint);
            self::assertStringNotContainsString('SECRET', $e->getMessage());
        }

        $served = self::server($seen);
        self::assertInstanceOf(Goodbye::class, end($served), 'what was read before the close is delivered first');
        self::assertCount(1, $connector->calls, 'no reconnect');
    }

    public function testAnIdleCloseReconnectsWhileASubscriptionIsLive(): void
    {
        $connector = new FakeConnector($this->gateway(static function (array $op, FakeConnection $c, int $i): void {
            if ($op['op'] === 'subscribe' && $i === 0) {
                $c->serverSend(['type' => 'goodbye', 'reason' => 'idle', 'reconnect_after_ms' => 0]);
                $c->serverClose(4410);
            }
        }));

        $this->read($this->stream([Subscription::quotes(['AAPL'])], $connector), static fn (Message $m): bool => $m instanceof Reconnected);

        self::assertCount(2, $connector->calls);
    }

    public function testAnIdleCloseEndsAnEndpointWithNothingSubscribed(): void
    {
        $connector = new FakeConnector($this->gateway(static function (array $op, FakeConnection $c): void {
            if ($op['op'] === 'subscribe') {
                $c->serverSend(['type' => 'unsubscribed', 'subscription_id' => 'sub_0']);
                $c->serverClose(4410);
            }
        }));
        $seen = [];

        foreach ($this->stream([Subscription::quotes(['AAPL'])], $connector) as $message) {
            $seen[] = $message;
        }

        self::assertSame(4410, end($seen) instanceof Closed ? end($seen)->code() : null);
        self::assertCount(1, $connector->calls);
    }

    public function testReplacedReconnectsWhenOptedIn(): void
    {
        $connector = new FakeConnector($this->gateway(static function (array $op, FakeConnection $c, int $i): void {
            if ($op['op'] === 'subscribe' && $i === 0) {
                $c->serverClose(4409);
            }
        }));
        $stream = $this->stream([Subscription::quotes(['AAPL'])], $connector, ['reconnectOnReplaced' => true]);

        $this->read($stream, static fn (Message $m): bool => $m instanceof Reconnected);

        self::assertCount(2, $connector->calls);
    }

    public function testGoodbyeSetsTheWaitBeforeTheReconnect(): void
    {
        $connector = new FakeConnector($this->gateway(static function (array $op, FakeConnection $c, int $i): void {
            if ($op['op'] === 'subscribe' && $i === 0) {
                $c->serverSend(['type' => 'goodbye', 'reason' => 'going_away', 'reconnect_after_ms' => 4000]);
                $c->serverClose(4503);
            }
        }));
        $stream = $this->stream([Subscription::quotes(['AAPL'])], $connector, ['random' => static fn (): float => 0.5]);

        $this->read($stream, static fn (Message $m): bool => $m instanceof Reconnected);

        self::assertSame([5.0], $this->clock->backoffs(), '4 s plus half of it again, at most 1.5 times');
    }

    public function testAReconnectNeverComesSoonerThanASecondEvenWhenTheServerAsksForNoWait(): void
    {
        $connector = new FakeConnector($this->gateway(static function (array $op, FakeConnection $c, int $i): void {
            if ($op['op'] === 'subscribe' && $i === 0) {
                $c->serverSend(['type' => 'goodbye', 'reason' => 'going_away', 'reconnect_after_ms' => 0]);
                $c->serverClose(1000);
            }
        }));
        $this->read($this->stream([Subscription::quotes(['AAPL'])], $connector), static fn (Message $m): bool => $m instanceof Reconnected);

        self::assertSame([1.0], $this->clock->backoffs(), 'a goodbye of 0 ms is not a tight loop');
    }

    public function testACleanCloseRightAfterConnectingBacksOffAndGrowsWithoutAStableConnection(): void
    {
        $connector = new FakeConnector($this->gateway(static function (array $op, FakeConnection $c): void {
            if ($op['op'] === 'subscribe') {
                $c->serverClose(1000);
            }
        }));
        $stream = $this->stream([Subscription::quotes(['AAPL'])], $connector, ['maxAttempts' => 4]);

        try {
            foreach ($stream as $_) {
            }
            self::fail('the stream should have given up');
        } catch (StreamException $e) {
            self::assertSame(StopReason::GaveUp, $e->reason);
        }

        self::assertSame([1.0, 2.0, 4.0, 8.0], $this->clock->backoffs(), 'a connection that closed at once is not a stable one: the back-off keeps growing');
    }

    public function testARetryAfterOfZeroIsStillASecondAndNeverShortensTheBackoffOfFailuresInARow(): void
    {
        $connector = new FakeConnector(function (FakeConnection $c, int $i): void {
            if ($i < 3) {
                throw new HandshakeFailed(503, 0);
            }

            ($this->gateway())($c, $i);
        });

        $this->read($this->stream([Subscription::quotes(['AAPL'])], $connector), static fn (Message $m): bool => $m instanceof Subscribed);

        self::assertSame([1.0, 2.0, 4.0], $this->clock->backoffs());
    }

    public function testASessionCallThatSaysRetryAfterIsWaitedForAndStillBacksOffExponentially(): void
    {
        $stream = new Stream(
            function (): StreamingSession {
                if (++$this->sessions <= 3) {
                    throw new \TradersPost\Exception\RateLimitException('slow down', 429, retryAfter: 1.0);
                }

                return $this->session($this->sessions);
            },
            [Subscription::quotes(['AAPL'])],
            $this->options(),
            new FakeConnector($this->gateway()),
            $this->clock,
        );

        $this->read($stream, static fn (Message $m): bool => $m instanceof Subscribed);

        self::assertSame([1.0, 2.0, 4.0], $this->clock->backoffs());
        self::assertSame(4, $this->sessions, 'one session call per try, none while waiting');
    }

    public function testARefusedHandshakeThatAnotherTryCannotChangeEndsTheEndpoint(): void
    {
        $connector = new FakeConnector(static function (FakeConnection $c, int $i): void {
            throw new HandshakeFailed(404);
        });

        try {
            foreach ($this->stream([Subscription::quotes(['AAPL'])], $connector) as $_) {
            }
            self::fail('the stream should have stopped');
        } catch (StreamException $e) {
            self::assertSame(StopReason::Refused, $e->reason);
        }

        self::assertCount(1, $connector->calls, 'one request, no retry');
    }

    public function testAnExpiredTicketIsRetriedOnceWithANewSession(): void
    {
        $connector = new FakeConnector(function (FakeConnection $c, int $i): void {
            if ($i === 0) {
                throw new HandshakeFailed(401);
            }

            ($this->gateway())($c, $i);
        });

        $this->read($this->stream([Subscription::quotes(['AAPL'])], $connector), static fn (Message $m): bool => $m instanceof Subscribed);

        self::assertSame(2, $this->sessions);
        self::assertCount(2, $connector->calls);
    }

    public function testASecondRefusalWith401InARowEndsTheStream(): void
    {
        $connector = new FakeConnector(static function (FakeConnection $c, int $i): void {
            throw new HandshakeFailed(401);
        });

        try {
            foreach ($this->stream([Subscription::quotes(['AAPL'])], $connector) as $_) {
            }
            self::fail('the stream should have stopped');
        } catch (StreamException $e) {
            self::assertSame(StopReason::Refused, $e->reason);
        }

        self::assertCount(2, $connector->calls, 'the first try and the one retry');
    }

    public function testTheCountOf401RefusalsStartsAgainAfterAConnectionThatReachedHello(): void
    {
        // 401, then a connection that says hello and is closed, then 401 again: one retry each time, so the stream goes on
        $connector = new FakeConnector(function (FakeConnection $c, int $i): void {
            if ($i === 0 || $i === 2) {
                throw new HandshakeFailed(401);
            }

            ($this->gateway(static function (array $op, FakeConnection $c, int $n): void {
                if ($op['op'] === 'subscribe' && $n === 1) {
                    $c->serverClose(1000);
                }
            }))($c, $i);
        });

        $this->read($this->stream([Subscription::quotes(['AAPL'])], $connector), static fn (Message $m, array $all): bool => $m instanceof Subscribed && count(array_filter($all, static fn (Message $x): bool => $x instanceof Connected)) === 2);

        self::assertCount(4, $connector->calls, 'two refused with 401, one retry each, a connection between them');
    }

    public function testBothEndpointsOpenOneSessionForTheirFirstConnections(): void
    {
        $connector = new FakeConnector($this->gateway());
        $stream = $this->stream([Subscription::quotes(['AAPL']), Subscription::trade()], $connector);

        $this->read($stream, static fn (Message $m, array $all): bool => count(array_filter($all, static fn (Message $x): bool => $x instanceof Subscribed)) === 2);

        self::assertSame(1, $this->sessions, 'one session call for the two endpoints');
        self::assertCount(2, $connector->calls);
    }

    public function testASessionShorterThanTheRenewLeadIsRenewedAtHalfItsLifeAndNeverInALoop(): void
    {
        $connector = new FakeConnector(function (FakeConnection $c, int $i): void {
            $this->gateway(expiresIn: 100.0)($c, $i);
            $inner = $c->onCommand;
            $renewals = 0;
            $c->onCommand = function (array $op, FakeConnection $c) use ($inner, &$renewals): void {
                if ($op['op'] !== 'reauthorize') {
                    $inner($op, $c);

                    return;
                }

                // the server keeps answering with a session shorter than `renewLead`
                $c->serverSend(['type' => 'reauthorized', 'id' => $op['id'], 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $this->clock->now() + 100)]);

                if (++$renewals === 2) {
                    $c->serverSend(['type' => 'quote', 'data' => ['symbol' => 'SECOND']]);
                }
            };
        });

        $this->read($this->stream([Subscription::quotes(['AAPL'])], $connector, ['renewLead' => 180.0]), static fn (Message $m): bool => $m instanceof Quote);

        $waits = $this->clock->backoffs();
        self::assertEqualsWithDelta(50.0, $waits[0], 8.0, 'half of the life, not at once');
        self::assertEqualsWithDelta(50.0, $waits[1], 8.0);
    }

    public function testAConsumerSlowerThanTheSilenceTimeoutDoesNotMakeALiveSocketLookSilent(): void
    {
        $connector = new FakeConnector($this->gateway(static function (array $op, FakeConnection $c): void {
            if ($op['op'] === 'subscribe') {
                for ($i = 1; $i <= 5; ++$i) {
                    $c->serverSend(['type' => 'quote', 'data' => ['symbol' => 'AAPL', 'last' => (string) $i]]);
                }
            }
        }));
        $stream = $this->stream([Subscription::quotes(['AAPL'])], $connector, ['queueSize' => 1, 'silenceTimeout' => 20.0]);
        $slept = false;
        $closed = false;

        $this->read($stream, static function (Message $m) use (&$slept, &$closed, $connector): bool {
            if ($m instanceof Quote && !$slept) {
                $slept = true;
                delay(0.05); // the reader waits on the full queue while the ping timer goes round (7 virtual seconds a turn)
                $closed = $connector->connections[0]->isClosed();
            }

            return $m instanceof Quote && $m->last() === '5';
        });

        self::assertFalse($closed, 'a socket that waits for its consumer is not silent');
    }

    public function testRetryAfterOfAHandshakeRefusedWith401IsHonouredAndTheMessageCarriesTheRefusal(): void
    {
        $connector = new FakeConnector(function (FakeConnection $c, int $i): void {
            if ($i === 0) {
                throw new HandshakeFailed(401, 11);
            }

            ($this->gateway())($c, $i);
        });

        $got = $this->read($this->stream([Subscription::quotes(['AAPL'])], $connector), static fn (Message $m): bool => $m instanceof Subscribed);

        $waiting = array_values(array_filter($got, static fn (Message $m): bool => $m instanceof Reconnecting));
        $error   = $waiting[0]->error();
        self::assertInstanceOf(HandshakeFailed::class, $error);
        self::assertSame(401, $error->status);
        self::assertSame([11.0], $this->clock->backoffs());
    }

    /** @return iterable<string, array{string, string}> */
    public static function expiriesNotAhead(): iterable
    {
        foreach (['hello', 'reauthorized'] as $frame) {
            yield $frame . ' in the past' => [$frame, '2020-01-01T00:00:00Z'];
            yield $frame . ' of now' => [$frame, 'now'];
        }
    }

    #[DataProvider('expiriesNotAhead')]
    public function testAnExpiryThatIsNotAheadSchedulesNoRenewal(string $frame, string $expiry): void
    {
        $pings = 0;
        $connector = new FakeConnector(function (FakeConnection $c) use (&$pings, $frame, $expiry): void {
            $at = fn (): string => $expiry === 'now' ? gmdate('Y-m-d\TH:i:s\Z', (int) $this->clock->now()) : $expiry;
            $c->onCommand = static function (array $op, FakeConnection $c) use (&$pings, $frame, $at): void {
                if ($op['op'] === 'subscribe') {
                    $c->serverSend(['type' => 'subscribed', 'id' => $op['id'], 'subscription_id' => 'sub_0', 'channels' => ['quotes'], 'accounts' => []]);

                    if ($frame === 'reauthorized') {
                        $c->serverSend(['type' => 'reauthorized', 'id' => 'r1', 'expires_at' => $at()]);
                    }
                }

                if ($op['op'] === 'ping') {
                    $c->serverSend(['type' => 'pong', 'id' => $op['id']]);

                    if (++$pings === 20) {
                        $c->serverSend(['type' => 'quote', 'data' => ['symbol' => 'LATER']]);
                    }
                }
            };
            $c->serverSend(['type' => 'hello', 'session_id' => 'ses_fake'] + ($frame === 'hello' ? ['expires_at' => $at()] : []));
        });

        $this->read($this->stream([Subscription::quotes(['AAPL'])], $connector), static fn (Message $m): bool => $m instanceof Quote);

        self::assertSame(1, $this->sessions, 'no session beyond the one of the connection');
        self::assertSame([], array_filter($connector->connections[0]->sent, static fn (array $c): bool => $c['op'] === 'reauthorize'));
    }

    public function testSilenceIsSeenInTimeWhateverThePingInterval(): void
    {
        $connector = new FakeConnector($this->gateway(pong: false));
        $stream = $this->stream([Subscription::quotes(['AAPL'])], $connector, ['pingInterval' => 2_000_000.0, 'silenceTimeout' => 1.0]);

        $this->read($stream, static fn (Message $m): bool => $m instanceof Reconnected);

        self::assertCount(2, $connector->calls);
    }

    public function testRetryAfterOfARefusedHandshakeIsHonoured(): void
    {
        $connector = new FakeConnector(function (FakeConnection $c, int $i): void {
            if ($i === 0) {
                throw new HandshakeFailed(503, 2);
            }

            ($this->gateway())($c, $i);
        });

        $this->read($this->stream([Subscription::quotes(['AAPL'])], $connector, ['random' => static fn (): float => 0.5]), static fn (Message $m): bool => $m instanceof Subscribed);

        self::assertSame([2.5], $this->clock->backoffs());
    }

    public function testAHostileRetryAfterIsHonouredForAtMostAnHour(): void
    {
        $connector = new FakeConnector(function (FakeConnection $c, int $i): void {
            if ($i === 0) {
                throw new HandshakeFailed(503, 315360000);
            }

            ($this->gateway())($c, $i);
        });

        $this->read($this->stream([Subscription::quotes(['AAPL'])], $connector, ['random' => static fn (): float => 0.5]), static fn (Message $m): bool => $m instanceof Subscribed);

        self::assertSame([3600.5], $this->clock->backoffs());
    }

    public function testTheBackoffGrowsAndStartsAgainAfterAStableConnection(): void
    {
        $failures = new FakeConnector(static function (FakeConnection $c, int $i): void {
            throw new ConnectFailed();
        });
        $stream = $this->stream([Subscription::quotes(['AAPL'])], $failures, ['maxAttempts' => 7]);

        try {
            foreach ($stream as $_) {
            }
        } catch (StreamException $e) {
            self::assertSame(StopReason::GaveUp, $e->reason);
        }

        self::assertSame([1.0, 2.0, 4.0, 8.0, 16.0, 30.0, 30.0], $this->clock->backoffs());

        $this->setUp();
        $stable = new FakeConnector($this->gateway(function (array $op, FakeConnection $c, int $i): void {
            if ($op['op'] === 'subscribe' && $i < 3) {
                $this->clock->time += $i === 0 ? 0 : 40; // the first connection drops at once, the next two stayed up
                $c->serverClose(4500);
            }
        }));

        $this->read($this->stream([Subscription::quotes(['AAPL'])], $stable), static fn (Message $m, array $all): bool => count(array_filter($all, static fn (Message $x): bool => $x instanceof Subscribed)) === 4);

        self::assertSame([1.0, 1.0, 1.0], array_slice($this->clock->backoffs(), 0, 3));
    }

    public function testABackoffEndsAtOnceWhenTheStreamIsStopped(): void
    {
        $stream = new Stream(
            fn (): StreamingSession => $this->session(++$this->sessions),
            [Subscription::quotes(['AAPL'])],
            $this->options(),
            new FakeConnector(static function (FakeConnection $c): void {
                throw new ConnectFailed();
            }),
            new SystemClock(),
        );
        $this->guard(0.05, $stream->stop(...));
        $started = microtime(true);

        foreach ($stream as $_) {
        }

        self::assertLessThan(0.5, microtime(true) - $started, 'the 1 second back-off was cut short');
    }

    public function testUnknownMessagesFieldsAndFramesNeverBreakTheStream(): void
    {
        $gateway = $this->gateway(static function (array $op, FakeConnection $c): void {
            if ($op['op'] === 'subscribe') {
                $c->serverSend(['type' => 'future.thing', 'x' => ['y' => 1]]);
                $c->serverSendText('not json at all');
                $c->serverSendText('[1,2,3]');
                $c->serverSend(['type' => 'error', 'id' => 's9', 'code' => 'brand_new_code', 'message' => 'hm', 'extra' => true]);
                $c->serverSend(['type' => 'quote', 'data' => ['symbol' => 'LAST']]);
            }
        });

        $got = $this->read($this->stream([Subscription::quotes(['AAPL'])], new FakeConnector($gateway)), static fn (Message $m): bool => $m instanceof Quote);

        $unknown = array_values(array_filter($got, static fn (Message $m): bool => $m instanceof Unknown));
        self::assertCount(1, $unknown);
        self::assertSame(['type' => 'future.thing', 'x' => ['y' => 1]], $unknown[0]->raw);
        $error = array_values(array_filter($got, static fn (Message $m): bool => $m instanceof ErrorMessage));
        self::assertSame('brand_new_code', $error[0]->code());
    }

    public function testASlowConsumerLosesNothingAndKeepsTheOrder(): void
    {
        $gateway = $this->gateway(static function (array $op, FakeConnection $c): void {
            if ($op['op'] === 'subscribe') {
                for ($i = 1; $i <= 40; ++$i) {
                    $c->serverSend(['type' => 'quote', 'data' => ['symbol' => 'AAPL', 'last' => (string) $i]]);
                }
            }
        });
        $stream = $this->stream([Subscription::quotes(['AAPL'])], new FakeConnector($gateway), ['queueSize' => 2]);
        $lasts = [];

        foreach ($stream as $message) {
            if ($message instanceof Quote) {
                $lasts[] = $message->last();
                delay(0.001);

                if (count($lasts) === 40) {
                    $stream->stop();
                }
            }
        }

        self::assertSame(array_map('strval', range(1, 40)), $lasts);
    }

    public function testASessionThatCannotBeOpenedForGoodIsRaisedAsIs(): void
    {
        $stream = new Stream(
            static fn (): StreamingSession => throw new AuthenticationException('bad token', 401),
            [Subscription::quotes(['AAPL'])],
            $this->options(),
            new FakeConnector($this->gateway()),
            $this->clock,
        );

        $this->expectException(AuthenticationException::class);

        foreach ($stream as $_) {
        }
    }

    public function testATransientSessionFailureBacksOffThenSucceeds(): void
    {
        $stream = new Stream(
            function (): StreamingSession {
                if (++$this->sessions === 1) {
                    throw new ServerException('busy', 503, retryAfter: 3);
                }

                return $this->session($this->sessions);
            },
            [Subscription::quotes(['AAPL'])],
            $this->options(),
            new FakeConnector($this->gateway()),
            $this->clock,
        );

        $this->read($stream, static fn (Message $m): bool => $m instanceof Subscribed);

        self::assertSame([3.0], $this->clock->backoffs());
    }

    public function testStateMessagesTellConnectingConnectedClosedAndReconnecting(): void
    {
        $connector = new FakeConnector($this->gateway(static function (array $op, FakeConnection $c, int $i): void {
            if ($op['op'] === 'subscribe' && $i === 0) {
                $c->serverClose(4500);
            }
        }));
        $got = $this->read($this->stream([Subscription::quotes(['AAPL'])], $connector), static fn (Message $m, array $all): bool => count(array_filter($all, static fn (Message $x): bool => $x instanceof Subscribed)) === 2);

        $types = array_map(static fn (Message $m): string => $m->type(), $got);
        self::assertSame(
            ['client.connecting', 'client.connected', 'hello', 'subscribed', 'client.closed', 'client.reconnecting', 'client.connecting', 'client.connected', 'client.reconnected', 'hello', 'subscribed'],
            $types,
        );
        $states = array_values(array_filter($got, static fn (Message $m): bool => $m instanceof StateMessage));
        self::assertInstanceOf(Connecting::class, $states[0]);
        self::assertSame(1, $states[0]->attempt());
        self::assertInstanceOf(Connected::class, $states[1]);
        self::assertSame(1, $states[1]->connection());
        self::assertInstanceOf(Closed::class, $states[2]);
        self::assertSame(4500, $states[2]->code());
        self::assertInstanceOf(Reconnecting::class, $states[3]);
        self::assertSame(1, $states[3]->attempt());
        self::assertSame(4500, $states[3]->closeCode());
        self::assertSame(1.0, $states[3]->delay());
        self::assertStringContainsString('4500', $states[3]->reason());
        self::assertInstanceOf(Connected::class, $states[5]);
        self::assertSame(2, $states[5]->connection());
    }

    public function testASessionThatCannotBeOpenedIsReportedAsReconnectingInsteadOfSilence(): void
    {
        $stream = new Stream(
            function (): StreamingSession {
                if (++$this->sessions <= 2) {
                    throw new ServerException('Streaming is not available right now.', 503);
                }

                return $this->session($this->sessions);
            },
            [Subscription::quotes(['AAPL'])],
            $this->options(),
            new FakeConnector($this->gateway()),
            $this->clock,
        );

        $got = $this->read($stream, static fn (Message $m): bool => $m instanceof Subscribed);

        $reconnecting = array_values(array_filter($got, static fn (Message $m): bool => $m instanceof Reconnecting));
        self::assertCount(2, $reconnecting);
        self::assertSame([1, 2], [$reconnecting[0]->attempt(), $reconnecting[1]->attempt()]);
        self::assertSame([1.0, 2.0], [$reconnecting[0]->delay(), $reconnecting[1]->delay()]);
        self::assertNull($reconnecting[0]->closeCode());
        self::assertStringContainsString('HTTP 503', $reconnecting[0]->reason());
        self::assertStringNotContainsString('SECRET', $reconnecting[0]->reason());
    }

    public function testAGatewayUrlMovesEverySocketButKeepsThePathOfTheEndpoint(): void
    {
        $connector = new FakeConnector($this->gateway());
        $this->read($this->stream([Subscription::quotes(['AAPL'])], $connector, ['gatewayUrl' => 'https://gw.local.test:8443']), static fn (Message $m): bool => $m instanceof Subscribed);

        self::assertSame('wss://gw.local.test:8443/market', $connector->calls[0]['url']);
        self::assertSame('wss://stream.test/market', (new StreamOptions())->endpointUrl('wss://stream.test/market'));
        self::assertSame('ws://127.0.0.1:9000/gw/stream/trading?x=1', (new StreamOptions(gatewayUrl: 'ws://127.0.0.1:9000/gw/'))->endpointUrl('wss://stream.test/stream/trading?x=1'));
    }

    public function testEveryErrorOfAStreamIsATradersPostException(): void
    {
        $raised = [
            new StreamException('over', Endpoint::Market, StopReason::Refused),
            new StreamingDependencyException('missing'),
        ];

        foreach ([static fn () => Subscription::quotes([]), static fn () => new StreamOptions(queueSize: 0), fn () => $this->stream([], new FakeConnector($this->gateway()))] as $call) {
            try {
                $call();
                $this->fail('should be refused');
            } catch (\Throwable $e) {
                $raised[] = $e;
            }
        }

        foreach ($raised as $e) {
            $this->assertInstanceOf(TradersPostException::class, $e, $e::class);
        }
    }

    public function testAGatewayUrlThatIsNotAWebSocketOrHttpAddressIsRefused(): void
    {
        $this->expectException(\TradersPost\Exception\InvalidArgumentException::class);

        new StreamOptions(gatewayUrl: 'ftp://nowhere');
    }

    public function testAnEndpointTheTokenHasNoScopeForEndsTheStream(): void
    {
        $stream = new Stream(
            fn (): StreamingSession => $this->session(++$this->sessions, trading: false),
            [Subscription::orders()],
            $this->options(),
            new FakeConnector($this->gateway()),
            $this->clock,
        );

        try {
            foreach ($stream as $_) {
            }
            self::fail('Expected a StreamException.');
        } catch (StreamException $e) {
            self::assertSame(StopReason::NoScope, $e->reason);
            self::assertSame(Endpoint::Trading, $e->endpoint);
        }
    }

    private const PAPER = ['connection_account_id' => '8f2b6d41-3c7e-4a90-9d15-2e6a4b7c1f03', 'mode' => 'paper', 'broker_slug' => 'traderspost', 'platform_broker_slug' => 'traderspost'];

    public function testAPaperAccountStreamsQuotesOnAMarketOnlySession(): void
    {
        $paper = ['name' => 'Paper', 'channels' => ['quotes']] + self::PAPER;
        $connector = new FakeConnector(function (FakeConnection $c, int $i) use ($paper): void {
            $c->onCommand = static function (array $op, FakeConnection $c): void {
                if (($op['op'] ?? null) === 'subscribe') {
                    $c->serverSend(['type' => 'subscribed', 'id' => $op['id'], 'subscription_id' => 'sub_0', 'channels' => ['quotes'], 'accounts' => [self::PAPER]]);
                    $c->serverSend(['type' => 'quote', 'subscriptions' => ['sub_0'], 'source' => self::PAPER, 'data' => ['symbol' => 'AAPL', 'bid' => '190.10', 'ask' => '190.12', 'status' => 'realtime'], 'ts' => '2026-01-02T15:04:06Z']);
                }
            };
            $c->serverSend(['type' => 'hello', 'protocol' => 'traderspost.stream.v1', 'session_id' => 'ses_fake', 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', (int) ($this->clock->now() + 10_000_000)), 'heartbeat_interval_ms' => 25000, 'accounts' => [$paper], 'sources' => [['source' => 'massive', 'channels' => ['quotes']], ['source' => 'traderspost', 'channels' => ['quotes']]]]);
        });
        $session = $this->session(++$this->sessions, trading: false, accounts: [$paper]); // the Paper account carries quotes only: no trading endpoint
        $accounts = $session->getAccounts();
        self::assertCount(1, $accounts);
        self::assertSame([StreamChannel::QUOTES], $accounts[0]->getChannels());

        $stream = new Stream(fn (): StreamingSession => $session, [Subscription::quotes(['AAPL'], accounts: 'all')], $this->options(), $connector, $this->clock);

        $got = $this->read($stream, static fn (Message $m): bool => $m instanceof Quote);

        self::assertSame(['wss://stream.test/market'], array_column($connector->calls, 'url'));
        self::assertSame(['id' => 's1', 'op' => 'subscribe', 'channels' => ['quotes'], 'symbols' => ['AAPL'], 'accounts' => 'all'], $connector->connections[0]->sent[0]);

        $server = self::server($got);
        self::assertInstanceOf(Hello::class, $server[0]);
        self::assertSame([self::PAPER['connection_account_id']], array_column($server[0]->accounts(), 'connection_account_id'));
        self::assertSame([['quotes']], array_column($server[0]->accounts(), 'channels'));
        self::assertSame('traderspost', $server[0]->accounts()[0]['broker_slug']);
        $quote = end($got);
        self::assertInstanceOf(Quote::class, $quote);
        self::assertSame(self::PAPER['connection_account_id'], $quote->source()['connection_account_id']);
        self::assertSame('190.10', $quote->bid());
    }

    public function testAMarketOnlySessionDeliversQuotesFromANamedSource(): void
    {
        $connector = new FakeConnector(function (FakeConnection $c, int $i): void {
            $c->onCommand = static function (array $op, FakeConnection $c): void {
                if (($op['op'] ?? null) === 'subscribe') {
                    $c->serverSend(['type' => 'subscribed', 'id' => $op['id'], 'subscription_id' => 'sub_0', 'channels' => ['quotes'], 'accounts' => [], 'sources' => [['source' => 'massive', 'state' => 'active']]]);
                    $c->serverSend(['type' => 'quote', 'subscriptions' => ['sub_0'], 'source' => ['source' => 'massive'], 'data' => ['symbol' => 'AAPL', 'bid' => '190.10', 'ask' => '190.12', 'status' => 'realtime'], 'ts' => '2026-01-02T15:04:06Z']);
                }
            };
            $c->serverSend(['type' => 'hello', 'protocol' => 'traderspost.stream.v1', 'session_id' => 'ses_fake', 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', (int) ($this->clock->now() + 10_000_000)), 'heartbeat_interval_ms' => 25000, 'accounts' => [], 'sources' => [['source' => 'massive', 'channels' => ['quotes']], ['source' => 'traderspost', 'channels' => ['quotes']]]]);
        });
        $stream = new Stream(
            fn (): StreamingSession => $this->session(++$this->sessions, trading: false),
            [Subscription::quotes(['AAPL'], sources: ['massive'])],
            $this->options(),
            $connector,
            $this->clock,
        );

        $got = $this->read($stream, static fn (Message $m): bool => $m instanceof Quote);

        self::assertSame(['wss://stream.test/market'], array_column($connector->calls, 'url'));
        self::assertSame(['id' => 's1', 'op' => 'subscribe', 'channels' => ['quotes'], 'symbols' => ['AAPL'], 'sources' => ['massive']], $connector->connections[0]->sent[0], 'naming only sources sends no accounts');

        $server = self::server($got);
        self::assertInstanceOf(Hello::class, $server[0]);
        self::assertSame(['massive', 'traderspost'], array_column($server[0]->sources(), 'source'));
        self::assertInstanceOf(Subscribed::class, $server[1]);
        self::assertSame([['source' => 'massive', 'state' => 'active']], $server[1]->sources());
        $quote = end($got);
        self::assertInstanceOf(Quote::class, $quote);
        self::assertSame(['source' => 'massive'], $quote->source());
    }

    public function testQuotesNameAccountsAndSourcesTogetherOnlyWhenAsked(): void
    {
        self::assertSame(['id' => 's1', 'op' => 'subscribe', 'channels' => ['quotes'], 'symbols' => ['AAPL'], 'accounts' => 'all'], Subscription::quotes(['AAPL'])->command('s1'));
        self::assertSame(['id' => 's1', 'op' => 'subscribe', 'channels' => ['quotes'], 'symbols' => ['AAPL'], 'accounts' => 'all', 'sources' => ['massive']], Subscription::quotes(['AAPL'], accounts: 'all', sources: ['massive'])->command('s1'));
        self::assertSame(['id' => 's1', 'op' => 'subscribe', 'channels' => ['quotes'], 'symbols' => ['AAPL'], 'sources' => ['traderspost']], Subscription::quotes(['AAPL'], sources: ['traderspost'])->command('s1'));
        // an empty list is not "left out": a filter that matched nothing must not widen to every account
        self::assertSame(['id' => 's1', 'op' => 'subscribe', 'channels' => ['quotes'], 'symbols' => ['AAPL'], 'sources' => []], Subscription::quotes(['AAPL'], sources: [])->command('s1'));
        self::assertSame(['id' => 's1', 'op' => 'subscribe', 'channels' => ['quotes'], 'symbols' => ['AAPL'], 'accounts' => []], Subscription::quotes(['AAPL'], accounts: [])->command('s1'));
    }

    public function testOrdersOnASessionWithNoTradingEndpointEndTheStreamWithAClearError(): void
    {
        $connector = new FakeConnector($this->gateway());
        $stream = new Stream(
            fn (): StreamingSession => $this->session(++$this->sessions, trading: false),
            [Subscription::quotes(['AAPL'], sources: ['massive']), Subscription::trade()],
            $this->options(),
            $connector,
            $this->clock,
        );
        $this->guard(5.0, $stream->stop(...));

        try {
            foreach ($stream as $_) {
            }
            self::fail('Expected a StreamException.');
        } catch (StreamException $e) {
            self::assertSame(StopReason::NoScope, $e->reason);
            self::assertSame(Endpoint::Trading, $e->endpoint);
            self::assertStringContainsString('The session has no trading endpoint', $e->getMessage());
            self::assertStringContainsString('none of its accounts carries orders and positions', $e->getMessage());
            self::assertStringContainsString('quotes only', $e->getMessage());
            self::assertStringNotContainsString('cannot stream', $e->getMessage());
            self::assertStringNotContainsString('SECRET', $e->getMessage());
        }

        self::assertNotContains('wss://stream.test/trading', array_column($connector->calls, 'url'));
    }

    public function testARefusedHandshakeNeverPutsTheTicketInTheError(): void
    {
        $stream = $this->stream([Subscription::quotes(['AAPL'])], new FakeConnector(static function (): void {
            throw new HandshakeFailed(403);
        }));

        try {
            foreach ($stream as $_) {
            }
            self::fail('Expected a StreamException.');
        } catch (StreamException $e) {
            self::assertSame(StopReason::AccessRemoved, $e->reason);
            self::assertStringNotContainsString('SECRET', $e->getMessage());
        }
    }

    public function testBothEndpointsRunAndOneIdlingDoesNotEndTheOther(): void
    {
        $connector = new FakeConnector(function (FakeConnection $c, int $i): void {
            $this->gateway(static function (array $op, FakeConnection $c) : void {
                if ($op['op'] === 'subscribe' && in_array('orders', (array) $op['channels'], true)) {
                    $c->serverSend(['type' => 'error', 'id' => $op['id'], 'code' => 'limit_exceeded', 'message' => 'Too many.']);
                    $c->serverClose(4410);
                } elseif ($op['op'] === 'subscribe') {
                    $c->serverSend(['type' => 'quote', 'data' => ['symbol' => 'STILL']]);
                }
            })($c, $i);
        });
        $stream = $this->stream([Subscription::quotes(['AAPL']), Subscription::trade()], $connector);

        $got = $this->read($stream, static fn (Message $m, array $all): bool => in_array('quote', array_map(static fn (Message $x): string => $x->type(), $all), true)
            && in_array(Endpoint::Trading, array_map(static fn (Message $x): Endpoint => $x->endpoint, $all), true)
            && $m instanceof Hello && $m->endpoint === Endpoint::Trading || $m instanceof Quote && count($all) > 6);

        $urls = array_column($connector->calls, 'url');
        sort($urls);
        self::assertSame(['wss://stream.test/market', 'wss://stream.test/trading'], $urls);
        self::assertContains('quote', array_map(static fn (Message $m): string => $m->type(), $got));
    }

    public function testStopClosesTheSocketsAndIsIdempotent(): void
    {
        $connector = new FakeConnector($this->gateway());
        $stream = $this->stream([Subscription::quotes(['AAPL'])], $connector);

        $this->read($stream, static fn (Message $m): bool => $m instanceof Subscribed);
        $stream->stop();
        $stream->stop();
        delay(0.01);

        self::assertTrue($connector->connections[0]->isClosed());
        self::assertSame(1000, $connector->connections[0]->closeCode());
    }

    /** @return iterable<string, array{list<Subscription>}> */
    public static function oneAndTwoEndpoints(): iterable
    {
        yield 'one endpoint' => [[Subscription::quotes(['AAPL'])]];
        yield 'both endpoints' => [[Subscription::quotes(['AAPL']), Subscription::trade()]];
    }

    /** @param list<Subscription> $subscriptions */
    #[DataProvider('oneAndTwoEndpoints')]
    public function testStopEndsAStreamThatWaitsOnATokenProvider(array $subscriptions): void
    {
        $waiting = new DeferredCancellation();
        $stream  = new Stream(
            // as a token provider that waits and takes no cancellation
            function () use ($waiting): StreamingSession {
                delay(3600.0, true, $waiting->getCancellation());

                return $this->session(1);
            },
            $subscriptions,
            $this->options(),
            new FakeConnector($this->gateway()),
            $this->clock,
        );
        $this->guard(5.0, static fn () => $waiting->cancel());
        $started = microtime(true);
        EventLoop::delay(0.05, $stream->stop(...));

        foreach ($stream as $_) {
        }

        self::assertLessThan(1.0, microtime(true) - $started);
        $waiting->cancel();
        delay(0.01); // the abandoned wait ends
    }

    /**
     * Plays a gateway whose connection `$i` lists `$hellos[$i]` in its `hello`. After the last subscription of the first one it sends
     * `access.changed`, or refuses the request ids of `$refused` which it did not answer, and then drops the socket, until there are
     * `$connections`.
     *
     * @param list<Subscription> $subscriptions of one endpoint
     * @param list<list<string>> $hellos        each account `id` or `id:mode`
     * @param list<string>       $removed
     * @param list<string>       $refused
     * @return array{FakeConnector, list<Message>}
     */
    private function changeAccess(array $subscriptions, array $hellos, array $removed = [], array $refused = [], int $connections = 2): array
    {
        $accounts = static fn (array $names): array => array_map(static function (string $name): array {
            [$id, $mode] = explode(':', $name . ':live');

            return ['connection_account_id' => $id, 'mode' => $mode];
        }, $names);
        $connector = new FakeConnector(function (FakeConnection $c, int $i) use ($subscriptions, $hellos, $removed, $refused, $accounts, $connections): void {
            $seen = 0;
            $c->onCommand = static function (array $op, FakeConnection $c) use (&$seen, $i, $subscriptions, $removed, $refused, $accounts, $connections): void {
                if ($op['op'] !== 'subscribe') {
                    return;
                }

                ++$seen;

                if ($i !== 0 || !\in_array($op['id'], $refused, true) || $seen > \count($subscriptions)) {
                    $c->serverSend(['type' => 'subscribed', 'id' => $op['id'], 'subscription_id' => 'sub_' . $op['id'], 'channels' => $op['channels'], 'accounts' => []]);
                }

                if ($seen !== \count($subscriptions) || $i !== 0) {
                    return;
                }

                if ($removed !== []) {
                    $c->serverSend(['type' => 'access.changed', 'added' => [], 'removed' => $accounts($removed), 'grant_version' => 2]);
                }

                foreach ($refused as $id) {
                    $c->serverSend(['type' => 'error', 'id' => $id, 'code' => 'not_found', 'message' => 'no such account']);
                }

                if ($connections > 1) {
                    EventLoop::queue(static fn () => $c->serverClose(1006));
                }
            };
            $c->serverSend(['type' => 'hello', 'session_id' => 'ses_fake', 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $this->clock->now() + 10_000_000), 'accounts' => $accounts($hellos[min($i, \count($hellos) - 1)]), 'sources' => []]);

            if ($i > 0 && $i < $connections - 1) {
                EventLoop::delay(0.01, static fn () => $c->serverClose(1006));
            }
        });
        $stream = $this->stream($subscriptions, $connector);
        $got = [];
        $settle = null;
        $this->guard(2.0, $stream->stop(...));

        foreach ($stream as $message) {
            $got[] = $message;
            $last = $connections > 1
                ? $message instanceof Connected && \count($connector->connections) >= $connections
                : $message instanceof Subscribed || $message instanceof ErrorMessage;

            if ($last && $settle === null) {
                $settle = EventLoop::delay(0.02, $stream->stop(...));
            }
        }

        return [$connector, $got];
    }

    /** @return list<array<string, mixed>> the subscribe commands of one connection, without `op`, `channels` */
    private static function subscribes(FakeConnector $connector, int $connection): array
    {
        return array_values(array_map(
            static fn (array $c): array => array_diff_key($c, ['op' => 0, 'channels' => 0]),
            array_filter($connector->connections[$connection]->sent, static fn (array $c): bool => ($c['op'] ?? '') === 'subscribe'),
        ));
    }

    public function testARemovedAccountIsNotSentAgainAfterAReconnect(): void
    {
        $orders = Subscription::orders(['kept', ['connection_account_id' => 'gone', 'mode' => 'live']]);

        [$connector] = $this->changeAccess([$orders, Subscription::positions()], [['kept', 'gone'], ['kept']], removed: ['gone']);

        self::assertSame([['id' => 's1', 'accounts' => ['kept']], ['id' => 's2', 'accounts' => 'all']], self::subscribes($connector, 1));
        self::assertSame(['kept', ['connection_account_id' => 'gone', 'mode' => 'live']], $orders->command('x')['accounts'], 'the caller\'s own is unchanged');
    }

    public function testAnAccountThatComesBackIsNotRestored(): void
    {
        [$connector] = $this->changeAccess([Subscription::orders(['kept', 'gone'])], [['kept', 'gone'], ['kept'], ['kept', 'gone']], removed: ['gone'], connections: 3);

        self::assertSame([['id' => 's1', 'accounts' => ['kept']]], self::subscribes($connector, 2));
    }

    public function testAnAccountWithAnotherModeStillListedIsKept(): void
    {
        [$connector] = $this->changeAccess([Subscription::orders(['two'])], [['two:live', 'two:paper'], ['two:live']], removed: ['two:paper']);

        self::assertSame([['id' => 's1', 'accounts' => ['two']]], self::subscribes($connector, 1));
    }

    /** @return iterable<string, array{list<string>}> what `access.changed` removes: nothing when the pair is first missed at the next `hello` */
    public static function removedWithItsMode(): iterable
    {
        yield 'told by access.changed' => [['two:live']];
        yield 'seen at the next hello' => [[]];
    }

    /** @param list<string> $removed */
    #[DataProvider('removedWithItsMode')]
    public function testAnAccountNamedWithARemovedModeIsNotSentAgain(array $removed): void
    {
        $named = Subscription::orders([['connection_account_id' => 'two', 'mode' => 'live'], 'other']);
        $any = Subscription::positions(['two']);
        $paper = Subscription::trade([['connection_account_id' => 'two', 'mode' => 'paper'], ['connection_account_id' => 'two', 'mode' => 'never-listed']]);

        [$connector] = $this->changeAccess([$named, $any, $paper], [['two:live', 'two:paper', 'other'], ['two:paper', 'other']], removed: $removed);

        self::assertSame([
            ['id' => 's1', 'accounts' => ['other']],
            ['id' => 's2', 'accounts' => ['two']],
            ['id' => 's3', 'accounts' => [['connection_account_id' => 'two', 'mode' => 'paper'], ['connection_account_id' => 'two', 'mode' => 'never-listed']]],
        ], self::subscribes($connector, 1));
    }

    public function testWithTheLastAccountRemovedOnlyTheSourcesAreSentAgain(): void
    {
        $quotes = Subscription::quotes(['AAPL'], accounts: ['gone'], sources: ['massive']);
        $gone = Subscription::quotes(['MSFT'], accounts: ['gone']);
        $other = Subscription::quotes(['TSLA'], accounts: ['kept']);

        [$connector] = $this->changeAccess([$quotes, $gone, $other], [['kept', 'gone'], ['kept']], removed: ['gone']);

        self::assertSame([
            ['id' => 's1', 'symbols' => ['AAPL'], 'sources' => ['massive']],
            ['id' => 's3', 'symbols' => ['TSLA'], 'accounts' => ['kept']],
        ], self::subscribes($connector, 1));
    }

    public function testAnAccountRemovedWhileDisconnectedIsDroppedAtTheNextHello(): void
    {
        [$connector] = $this->changeAccess([Subscription::orders(['kept', 'gone', 'never-listed']), Subscription::positions(['gone'])], [['kept', 'gone'], ['kept']]);

        self::assertSame([['id' => 's1', 'accounts' => ['kept', 'never-listed']], ['id' => 's2', 'accounts' => ['gone']]], self::subscribes($connector, 1), 'with nothing left it is sent as it was, so that the refusal tells');
    }

    public function testAPendingSubscriptionRefusedForTheRemovedAccountIsSentOnceWithoutIt(): void
    {
        [$connector, $got] = $this->changeAccess([Subscription::orders(['kept', 'gone'])], [['kept', 'gone']], removed: ['gone'], refused: ['s1'], connections: 1);

        self::assertSame([['id' => 's1', 'accounts' => ['kept', 'gone']], ['id' => 's1', 'accounts' => ['kept']]], self::subscribes($connector, 0));
        self::assertSame([], array_values(array_filter($got, static fn (Message $m): bool => $m instanceof ErrorMessage)));
    }

    public function testAStreamIsReadOnce(): void
    {
        $stream = $this->stream([Subscription::quotes(['AAPL'])], new FakeConnector($this->gateway()));
        $stream->stop();
        foreach ($stream as $_) {
        }

        $this->expectException(\LogicException::class);
        foreach ($stream as $_) {
        }
    }

    public function testAMissingPackageSaysWhatToInstall(): void
    {
        $this->expectException(StreamingDependencyException::class);
        $this->expectExceptionMessage('composer require vendor/package');

        Dependencies::require('Not\\A\\Class', 'vendor/package');
    }

    public function testASubscriptionAddedWhileRunningIsSentOnTheLiveSocketAndAgainAfterAReconnect(): void
    {
        $connector = new FakeConnector($this->gateway());
        $stream = $this->stream([Subscription::quotes(['AAPL'])], $connector);
        $id = null;
        $dropped = false;

        $this->read($stream, static function (Message $m) use ($stream, $connector, &$id, &$dropped): bool {
            if ($m instanceof Subscribed && $id === null) {
                $id = $stream->subscribe(Subscription::quotes(['MSFT']));
            } elseif ($m instanceof Subscribed && $m->requestId() === $id && !$dropped) {
                $dropped = true;
                $connector->connections[0]->serverClose(4500);
            }

            return isset($connector->connections[1]) && $m instanceof Subscribed && $m->requestId() === $id;
        });

        self::assertSame('s2', $id);
        self::assertSame(['s1', 's2'], self::subscribed($connector->connections[0]));
        self::assertSame(['s1', 's2'], self::subscribed($connector->connections[1]));
    }

    public function testAnEndedSubscriptionIsToldToTheServerAndNotSentAgain(): void
    {
        $connector = new FakeConnector($this->gateway());
        $stream = $this->stream([Subscription::quotes(['AAPL']), Subscription::quotes(['MSFT'])], $connector);
        $ended = [];

        $this->read($stream, static function (Message $m) use ($stream, $connector, &$ended): bool {
            if ($m instanceof Subscribed && $m->requestId() === 's2' && $ended === []) {
                $ended = [$stream->unsubscribe('s2'), $stream->unsubscribe('s2'), $stream->unsubscribe('nope')];
                $connector->connections[0]->serverClose(4500);
            }

            return isset($connector->connections[1]) && $m instanceof Subscribed;
        });

        self::assertSame([true, false, false], $ended);
        $unsubscribes = array_values(array_filter($connector->connections[0]->sent, static fn (array $c): bool => $c['op'] === 'unsubscribe'));
        self::assertSame([['op' => 'unsubscribe', 'id' => 'u1', 'subscription_id' => 'sub_0']], $unsubscribes);
        self::assertSame(['s1'], self::subscribed($connector->connections[1]));
    }

    public function testASubscriptionEndedBeforeItsAnswerIsUnsubscribedWhenTheAnswerArrives(): void
    {
        $connector = new FakeConnector($this->gateway());
        $stream = $this->stream([Subscription::quotes(['AAPL'])], $connector);
        $id = null;

        $this->read($stream, static function (Message $m) use ($stream, &$id): bool {
            if ($m instanceof Hello) {
                delay(0.01); // the subscribe of the stream is on the wire
                $id = $stream->subscribe(Subscription::quotes(['MSFT']));
                $stream->unsubscribe($id);
            }

            return $m instanceof Subscribed && $m->requestId() === $id;
        });
        delay(0.01);

        self::assertSame(['subscribe', 'subscribe', 'unsubscribe'], array_values(array_diff($connector->connections[0]->ops(), ['ping'])));
    }

    public function testASubscriptionMadeBeforeTheStreamIsReadIsSentWithTheOthersAndOpensItsEndpoint(): void
    {
        $connector = new FakeConnector($this->gateway());
        $stream = $this->stream([Subscription::quotes(['AAPL'])], $connector);
        $id = $stream->subscribe(Subscription::orders());
        $seen = [];

        $this->read($stream, static function (Message $m) use (&$seen): bool {
            if ($m instanceof Subscribed) {
                $seen[$m->requestId()] = true;
            }

            return count($seen) === 2;
        });

        self::assertSame('s2', $id);
        self::assertCount(2, $connector->calls);
    }

    public function testASubscribeReopensAnEndpointThatEndedAsIdleWhileTheStreamRuns(): void
    {
        $connector = new FakeConnector($this->gateway(static function (array $op, FakeConnection $c, int $i): void {
            if ($op['op'] === 'subscribe' && ($op['id'] ?? '') === 's1') {
                $c->serverSend(['type' => 'unsubscribed', 'subscription_id' => 'sub_' . $i]);
                $c->serverClose(4410);
            }
        }));
        $stream = $this->stream([Subscription::quotes(['AAPL']), Subscription::orders()], $connector);
        $id = null;

        $this->read($stream, static function (Message $m) use ($stream, &$id): bool {
            if ($m instanceof Closed && $m->code() === 4410 && $id === null) {
                delay(0.01); // the endpoint has ended
                $id = $stream->subscribe(Subscription::quotes(['MSFT']));
            }

            return $m instanceof Subscribed && $m->requestId() === $id;
        });

        self::assertSame('s3', $id);
        self::assertCount(3, $connector->calls);
        self::assertSame(['s3'], self::subscribed($connector->connections[2]));
    }

    public function testASubscribeToAnEndpointTheSessionLacksKeepsTheRunningStream(): void
    {
        $connector = new FakeConnector($this->gateway());
        $stream = new Stream(
            fn (): StreamingSession => $this->session(++$this->sessions, trading: false),
            [Subscription::quotes(['AAPL'])],
            $this->options(),
            $connector,
            $this->clock,
        );
        $id = $refused = $next = null;

        $this->read($stream, static function (Message $m) use ($stream, &$id, &$refused, &$next): bool {
            if ($m instanceof Subscribed && $id === null) {
                $id = $stream->subscribe(Subscription::orders());
            } elseif ($m instanceof ErrorMessage) {
                $refused = $m;
                $next = $stream->subscribe(Subscription::quotes(['MSFT']));
            }

            return $m instanceof Subscribed && $m->requestId() === $next;
        });

        self::assertInstanceOf(ErrorMessage::class, $refused);
        self::assertSame($id, $refused->requestId());
        self::assertSame('no_endpoint', $refused->code());
        self::assertSame(Endpoint::Trading, $refused->endpoint);
        self::assertStringContainsString('The session has no trading endpoint', (string) $refused->message());
    }

    public function testAnAddedEndpointTheSessionLacksEndsTheStreamWhenNothingElseIsSubscribed(): void
    {
        $connector = new FakeConnector($this->gateway());
        $stream = new Stream(
            fn (): StreamingSession => $this->session(++$this->sessions, trading: false),
            [Subscription::quotes(['AAPL'])],
            $this->options(),
            $connector,
            $this->clock,
        );

        try {
            $this->read($stream, static function (Message $m) use ($stream): bool {
                if ($m instanceof Subscribed) {
                    $stream->unsubscribe('s1');
                    $stream->subscribe(Subscription::orders());
                }

                return false;
            });
            self::fail('Expected a StreamException.');
        } catch (StreamException $e) {
            self::assertSame(StopReason::NoScope, $e->reason);
            self::assertSame(Endpoint::Trading, $e->endpoint);
        }
    }

    public function testATokenProviderThatFailsForAnEndpointThatJoinsAConnectedStreamIsRetried(): void
    {
        $connector = new FakeConnector($this->gateway());
        $stream = new Stream(
            function (): StreamingSession {
                if (++$this->sessions === 2) {
                    throw new TokenProviderException('the refresh failed');
                }

                return $this->session($this->sessions);
            },
            [Subscription::quotes(['AAPL'])],
            $this->options(),
            $connector,
            $this->clock,
        );
        $id = null;

        $this->read($stream, static function (Message $m) use ($stream, &$id): bool {
            if ($m instanceof Subscribed && $id === null) {
                $id = $stream->subscribe(Subscription::orders());
            }

            return $m instanceof Subscribed && $m->requestId() === $id;
        });

        self::assertSame(3, $this->sessions);
    }

    public function testASubscribeWhileTheStreamEndsOnAFinalCloseIsRefused(): void
    {
        $connector = new FakeConnector($this->gateway(static function (array $op, FakeConnection $c): void {
            if ($op['op'] === 'subscribe') {
                $c->serverSend(['type' => 'quote', 'symbol' => 'AAPL']); // fills the queue
                $c->serverClose(4403);
            }
        }));
        // a queue of one: the loop waits for this reader on every message, the close included
        $stream = $this->stream([Subscription::quotes(['AAPL'])], $connector, ['queueSize' => 1]);
        $refused = null;

        try {
            $this->read($stream, static function (Message $m) use ($stream, &$refused): bool {
                if ($m instanceof Subscribed) {
                    delay(0.01); // the server has closed: the loop now waits for this reader to take the close
                    try {
                        $stream->subscribe(Subscription::quotes(['MSFT']));
                    } catch (\LogicException $e) {
                        $refused = $e;
                    }
                }

                return false;
            });
            self::fail('Expected a StreamException.');
        } catch (StreamException $e) {
            self::assertSame(StopReason::AccessRemoved, $e->reason);
        }

        self::assertInstanceOf(\LogicException::class, $refused);
    }

    public function testASubscribeWhileTheSocketOfARefusedStreamClosesIsRefused(): void
    {
        $stream = null;
        $refused = null;
        $connector = new FakeConnector(static function (FakeConnection $c) use (&$stream, &$refused): void {
            $c->onCommand = static function (array $op, FakeConnection $c): void {
                if ($op['op'] === 'subscribe') {
                    $c->serverSend(['type' => 'error', 'id' => $op['id'], 'code' => 'limit_exceeded', 'message' => 'Too many symbols.']);
                }
            };
            $c->onClose = static function () use (&$stream, &$refused): void {
                try {
                    $stream?->subscribe(Subscription::quotes(['MSFT']));
                } catch (\LogicException $e) {
                    $refused = $e;
                }
            };
            $c->serverSend(['type' => 'hello', 'session_id' => 's', 'expires_at' => '2030-01-01T00:00:00Z']);
        });
        $stream = $this->stream([Subscription::quotes(['AAPL'])], $connector);

        try {
            $this->read($stream, static fn (Message $m): bool => false);
            self::fail('Expected a StreamException.');
        } catch (StreamException $e) {
            self::assertSame(StopReason::SubscriptionRefused, $e->reason);
        }

        self::assertInstanceOf(\LogicException::class, $refused);
    }

    public function testASubscribeAfterTheStreamHasEndedIsRefused(): void
    {
        $connector = new FakeConnector($this->gateway());
        $stream = $this->stream([Subscription::quotes(['AAPL'])], $connector);
        $this->read($stream, static fn (Message $m): bool => $m instanceof Subscribed);

        $this->expectException(\LogicException::class);
        $stream->subscribe(Subscription::quotes(['MSFT']));
    }

    /** @return list<string> the request ids of the subscribes sent on a connection */
    private static function subscribed(FakeConnection $connection): array
    {
        return array_values(array_map(static fn (array $c): string => (string) $c['id'], array_filter($connection->sent, static fn (array $c): bool => $c['op'] === 'subscribe')));
    }

    /**
     * @param list<Subscription>   $subscriptions
     * @param array<string, mixed> $options
     */
    private function stream(array $subscriptions, FakeConnector $connector, array $options = []): Stream
    {
        return new Stream(
            fn (): StreamingSession => $this->session(++$this->sessions),
            $subscriptions,
            $this->options($options),
            $connector,
            $this->clock,
        );
    }

    /** @param array<string, mixed> $overrides */
    private function options(array $overrides = []): StreamOptions
    {
        return new StreamOptions(...($overrides + ['pingInterval' => 7.0, 'silenceTimeout' => 1e9, 'random' => static fn (): float => 0.0]));
    }

    /** @param list<array<string, mixed>> $accounts */
    private function session(int $number, bool $market = true, bool $trading = true, array $accounts = []): StreamingSession
    {
        $endpoints = [];

        foreach (['market' => $market, 'trading' => $trading] as $name => $on) {
            if ($on) {
                $endpoints[$name] = ['url' => 'wss://stream.test/' . $name, 'ticket' => 'SECRET-' . $number, 'expires_at' => '2026-01-02T15:05:05Z'];
            }
        }

        $session = ObjectSerializer::deserialize(
            json_decode((string) json_encode(['subprotocol' => 'traderspost.v1', 'endpoints' => $endpoints, 'accounts' => $accounts, 'limits' => ['max_connections' => 2, 'max_subscriptions' => 25, 'max_symbols' => 100, 'max_message_bytes' => 16384]])),
            StreamingSession::class,
        );
        self::assertInstanceOf(StreamingSession::class, $session);

        return $session;
    }

    /**
     * The server: a hello when the socket opens, `subscribed` for a `subscribe`, `pong` for a `ping`, `reauthorized` for a `reauthorize`.
     *
     * @param (\Closure(array<string, mixed>, FakeConnection, int): void)|null $react what else the server does on a command
     *
     * @return \Closure(FakeConnection, int): void
     */
    private function gateway(?\Closure $react = null, float $expiresIn = 10_000_000.0, bool $pong = true): \Closure
    {
        return function (FakeConnection $c, int $i) use ($react, $expiresIn, $pong): void {
            $c->onCommand = function (array $op, FakeConnection $c) use ($react, $i, $pong): void {
                match ($op['op'] ?? null) {
                    'subscribe' => $c->serverSend(['type' => 'subscribed', 'id' => $op['id'], 'subscription_id' => 'sub_' . $i, 'channels' => $op['channels'], 'accounts' => []]),
                    'ping' => $pong ? $c->serverSend(['type' => 'pong', 'id' => $op['id']]) : null,
                    'reauthorize' => $c->serverSend(['type' => 'reauthorized', 'id' => $op['id'], 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $this->clock->now() + 10_000_000)]),
                    default => null,
                };

                if ($react !== null) {
                    $react($op, $c, $i);
                }
            };
            $c->serverSend(['type' => 'hello', 'protocol' => 'traderspost.stream.v1', 'session_id' => 'ses_fake', 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', (int) ($this->clock->now() + $expiresIn)), 'heartbeat_interval_ms' => 25000, 'accounts' => [], 'sources' => []]);
        };
    }

    public function testAHelloWithoutAnExpiryDoesNotStartARenewalLoop(): void
    {
        $pings = 0;
        $connector = new FakeConnector(static function (FakeConnection $c) use (&$pings): void {
            $c->onCommand = static function (array $op, FakeConnection $c) use (&$pings): void {
                if ($op['op'] === 'subscribe') {
                    $c->serverSend(['type' => 'subscribed', 'id' => $op['id'], 'subscription_id' => 'sub_0', 'channels' => ['quotes'], 'accounts' => []]);
                }

                if ($op['op'] === 'ping') {
                    $c->serverSend(['type' => 'pong', 'id' => $op['id']]);

                    if (++$pings === 20) {
                        $c->serverSend(['type' => 'quote', 'data' => ['symbol' => 'LATER']]);
                    }
                }
            };
            $c->serverSend(['type' => 'hello', 'session_id' => 'ses_fake']);
        });

        $this->read($this->stream([Subscription::quotes(['AAPL'])], $connector), static fn (Message $m): bool => $m instanceof Quote);

        self::assertSame(1, $this->sessions, 'no expiry to renew before: the session ends with 4401 and the loop reconnects');
        self::assertSame([], array_filter($connector->connections[0]->sent, static fn (array $c): bool => $c['op'] === 'reauthorize'));
    }

    public function testARefusedSubscriptionWithNoOtherOneEndsTheStreamAfterItsMessage(): void
    {
        $connector = new FakeConnector($this->refusing(['s1']));
        $stream = $this->stream([Subscription::quotes(['AAPL'])], $connector);
        $seen = [];

        try {
            foreach ($stream as $message) {
                $seen[] = $message;
            }
            self::fail('The iteration should have thrown.');
        } catch (StreamException $e) {
            self::assertSame(StopReason::SubscriptionRefused, $e->reason);
            self::assertSame(Endpoint::Market, $e->endpoint);
            self::assertSame('s1', $e->requestId);
            self::assertStringContainsString('s1', $e->getMessage());
            self::assertStringContainsString('limit_exceeded', $e->getMessage());
        }

        $served = self::server($seen);
        self::assertInstanceOf(ErrorMessage::class, end($served));
        self::assertCount(1, $connector->calls, 'no reconnect');
    }

    public function testARefusedSubscriptionBesideALiveOneIsOnlyAMessage(): void
    {
        $connector = new FakeConnector($this->refusing(['s1']));
        $stream = $this->stream([Subscription::quotes(['AAPL']), Subscription::quotes(['MSFT'])], $connector);

        $got = self::server($this->read($stream, static fn (Message $m): bool => $m instanceof Subscribed));

        self::assertSame(['hello', 'error', 'subscribed'], array_map(static fn (Message $m): string => $m->type(), $got));
    }

    public function testEverySubscriptionRefusedEndsTheStream(): void
    {
        $connector = new FakeConnector($this->refusing(['s1', 's2']));
        $stream = $this->stream([Subscription::quotes(['AAPL']), Subscription::quotes(['MSFT'])], $connector);

        try {
            iterator_to_array($stream->messages(), false);
            self::fail('The iteration should have thrown.');
        } catch (StreamException $e) {
            self::assertSame('s2', $e->requestId);
        }
    }

    public function testARefusalOnOneEndpointLeavesTheStreamToTheOther(): void
    {
        $connector = new FakeConnector($this->gateway(static function (array $op, FakeConnection $c): void {
            if (($op['channels'] ?? []) === ['quotes']) {
                $c->serverSend(['type' => 'quote', 'data' => ['symbol' => 'AAPL']]);
            }
        }));
        // the trading endpoint answers its subscribe with a refusal and no `subscribed`
        $connector = new FakeConnector(function (FakeConnection $c, int $i): void {
            $c->onCommand = static function (array $op, FakeConnection $c): void {
                if ($op['op'] !== 'subscribe') {
                    return;
                }

                if ($op['channels'] === ['quotes']) {
                    $c->serverSend(['type' => 'subscribed', 'id' => $op['id'], 'subscription_id' => 'sub_q', 'channels' => ['quotes'], 'accounts' => []]);
                    $c->serverSend(['type' => 'quote', 'data' => ['symbol' => 'AAPL']]);
                } else {
                    $c->serverSend(['type' => 'error', 'id' => $op['id'], 'code' => 'not_found', 'message' => 'Unknown account.']);
                }
            };
            $c->serverSend(['type' => 'hello', 'session_id' => 'ses', 'accounts' => [], 'sources' => []]);
        });
        $stream = $this->stream([Subscription::quotes(['AAPL']), Subscription::orders()], $connector);

        $types = [];
        $this->read($stream, static function (Message $m) use (&$types): bool {
            $types[$m->type()] = true;

            return isset($types['quote'], $types['error']);
        });

        self::assertArrayHasKey('error', $types);
    }

    public function testAnErrorThatAnswersNoSubscribeKeepsTheStream(): void
    {
        $connector = new FakeConnector($this->gateway(static function (array $op, FakeConnection $c): void {
            if ($op['op'] === 'ping') {
                $c->serverSend(['type' => 'error', 'id' => $op['id'], 'code' => 'internal_error', 'message' => 'No.']);
                $c->serverSend(['type' => 'quote', 'data' => ['symbol' => 'AAPL']]);
            }
        }));

        $got = $this->read($this->stream([Subscription::quotes(['AAPL'])], $connector), static fn (Message $m): bool => $m instanceof Quote);

        self::assertInstanceOf(Quote::class, end($got));
    }

    /**
     * A gateway that refuses the subscribe commands named and accepts the others.
     *
     * @param list<string> $ids
     */
    private function refusing(array $ids): \Closure
    {
        return function (FakeConnection $c) use ($ids): void {
            $c->onCommand = static function (array $op, FakeConnection $c) use ($ids): void {
                if ($op['op'] !== 'subscribe') {
                    return;
                }

                in_array($op['id'], $ids, true)
                    ? $c->serverSend(['type' => 'error', 'id' => $op['id'], 'code' => 'limit_exceeded', 'message' => 'Too many symbols.'])
                    : $c->serverSend(['type' => 'subscribed', 'id' => $op['id'], 'subscription_id' => 'sub_' . $op['id'], 'channels' => $op['channels'], 'accounts' => []]);
            };
            $c->serverSend(['type' => 'hello', 'session_id' => 'ses', 'accounts' => [], 'sources' => []]);
        };
    }

    /**
     * What the server sent: the messages without the state messages the SDK makes.
     *
     * @param list<Message> $messages
     *
     * @return list<Message>
     */
    private static function server(array $messages): array
    {
        return array_values(array_filter($messages, static fn (Message $m): bool => !$m instanceof StateMessage));
    }

    /**
     * Read the stream until `$until` says so (or five seconds pass), then stop it.
     *
     * @param \Closure(Message, list<Message>): bool $until
     *
     * @return list<Message>
     */
    private function read(Stream $stream, \Closure $until): array
    {
        $got = [];
        $this->guard(5.0, $stream->stop(...));

        try {
            foreach ($stream as $message) {
                $got[] = $message;

                if ($until($message, $got)) {
                    break;
                }
            }
        } finally {
            $stream->stop();
        }

        self::assertNotSame([], $got);

        return $got;
    }
}
