<?php

declare(strict_types=1);

namespace TradersPost\Tests\Streaming;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use TradersPost\Exception\AuthenticationException;
use TradersPost\Exception\ServerException;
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
    private int $sessions = 0;

    private FakeClock $clock;

    protected function setUp(): void
    {
        $this->sessions = 0;
        $this->clock = new FakeClock();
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
        $frames = array_values(array_filter(TypedMessageTest::realFrames(), static fn (array $f): bool => $f['type'] !== 'quote'));
        $connector = new FakeConnector($this->gateway(static function (array $op, FakeConnection $c) use ($frames): void {
            if ($op['op'] === 'subscribe') {
                foreach ($frames as $frame) {
                    $c->serverSend($frame);
                }
            }
        }));

        $got = $this->read($this->stream([Subscription::orders()], $connector), static fn (Message $m): bool => $m instanceof PositionEvent);
        $messages = self::server($got);

        $orders = array_values(array_filter($messages, static fn (Message $m): bool => $m instanceof OrderEvent));
        self::assertSame(['created', 'updated', 'replaced', 'canceled', 'filled'], array_map(static fn (OrderEvent $m): ?string => $m->event(), $orders));
        self::assertSame(array_map(static fn (OrderEvent $m): string => $m->order()['status'], $orders), array_map(static fn (OrderEvent $m): ?string => $m->toOrder()?->getStatus()?->value, $orders));
        self::assertNotNull($orders[count($orders) - 1]->fill());
        $snapshots = array_values(array_filter($messages, static fn (Message $m): bool => $m instanceof Snapshot));
        self::assertCount(2, $snapshots);
        self::assertNotSame([], $snapshots[0]->orders());
        self::assertNotSame([], $snapshots[1]->positions());
        $position = end($messages);
        self::assertInstanceOf(PositionEvent::class, $position);
        self::assertSame('BTC-USD', $position->toPosition()?->symbol);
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

    public function testAFailedRenewalReplacesTheConnection(): void
    {
        $connector = new FakeConnector($this->gateway(expiresIn: 300.0));
        $stream = new Stream(
            function (): StreamingSession {
                if (++$this->sessions === 2) {
                    throw new ServerException('down', 503);
                }

                return $this->session($this->sessions);
            },
            [Subscription::quotes(['AAPL'])],
            $this->options(['renewLead' => 180.0]),
            $connector,
            $this->clock,
        );

        $got = $this->read($stream, static fn (Message $m): bool => $m instanceof Reconnected);

        self::assertInstanceOf(Reconnected::class, end($got));
        self::assertCount(2, $connector->calls);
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

    public function testAnIdleCloseEndsTheIterationWithoutAnError(): void
    {
        $connector = new FakeConnector($this->gateway(static function (array $op, FakeConnection $c): void {
            if ($op['op'] === 'subscribe') {
                $c->serverSend(['type' => 'goodbye', 'reason' => 'idle', 'reconnect_after_ms' => 0]);
                $c->serverClose(4410);
            }
        }));
        $seen = [];

        foreach ($this->stream([Subscription::quotes(['AAPL'])], $connector) as $message) {
            $seen[] = $message;
        }

        self::assertSame(['hello', 'subscribed', 'goodbye'], array_map(static fn (Message $m): string => $m->type(), self::server($seen)));
        self::assertSame(['client.connecting', 'client.connected', 'hello', 'subscribed', 'goodbye', 'client.closed'], array_map(static fn (Message $m): string => $m->type(), $seen));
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
        EventLoop::delay(0.05, $stream->stop(...));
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

    public function testAGatewayUrlThatIsNotAWebSocketOrHttpAddressIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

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

    private function session(int $number, bool $market = true, bool $trading = true): StreamingSession
    {
        $endpoints = [];

        foreach (['market' => $market, 'trading' => $trading] as $name => $on) {
            if ($on) {
                $endpoints[$name] = ['url' => 'wss://stream.test/' . $name, 'ticket' => 'SECRET-' . $number, 'expires_at' => '2026-01-02T15:05:05Z'];
            }
        }

        $session = ObjectSerializer::deserialize(
            json_decode((string) json_encode(['subprotocol' => 'traderspost.v1', 'endpoints' => $endpoints, 'accounts' => [], 'limits' => ['max_connections' => 2, 'max_subscriptions' => 25, 'max_symbols' => 100, 'max_message_bytes' => 16384]])),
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
        $guard = EventLoop::delay(5.0, $stream->stop(...));

        try {
            foreach ($stream as $message) {
                $got[] = $message;

                if ($until($message, $got)) {
                    break;
                }
            }
        } finally {
            EventLoop::cancel($guard);
            $stream->stop();
        }

        self::assertNotSame([], $got);

        return $got;
    }
}
