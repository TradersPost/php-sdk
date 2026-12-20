<?php

declare(strict_types=1);

namespace TradersPost\Tests\Streaming;

use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use TradersPost\Model\StreamingSession;
use TradersPost\ObjectSerializer;
use TradersPost\Streaming\AmpConnector;
use TradersPost\Streaming\HandshakeFailed;
use TradersPost\Streaming\Message\Message;
use TradersPost\Streaming\Message\Quote;
use TradersPost\Streaming\StopReason;
use TradersPost\Streaming\Stream;
use TradersPost\Streaming\StreamException;
use TradersPost\Streaming\StreamOptions;
use TradersPost\Streaming\Subscription;

/** The default transport (amphp/websocket-client) against a real WebSocket server on the loopback interface. */
final class AmpTransportTest extends TestCase
{
    private AmpGateway $gateway;

    protected function setUp(): void
    {
        $this->gateway = new AmpGateway();
        $this->gateway->start();
    }

    protected function tearDown(): void
    {
        $this->gateway->stop();
    }

    public function testTheHandshakeCarriesTheBearerTicketAndTheSubprotocolAndMessagesFlowBothWays(): void
    {
        $stream = $this->stream('ok', [Subscription::quotes(['AAPL'])], new StreamOptions(pingInterval: 0.05));
        $guard = EventLoop::delay(10.0, $stream->stop(...));
        $types = [];
        $quote = null;

        foreach ($stream as $message) {
            $types[] = $message->type();

            if ($message instanceof Quote) {
                $quote = $message;
                EventLoop::delay(0.2, $stream->stop(...)); // long enough for a ping to be answered
            }
        }

        EventLoop::cancel($guard);

        self::assertSame(['hello', 'subscribed', 'quote'], $types, 'the pongs are the stream\'s own business');
        self::assertInstanceOf(Quote::class, $quote);
        self::assertSame('190.1100', $quote->last());
        self::assertSame('ok-1', $this->gateway->connections[0]['ticket']);
        self::assertSame('traderspost.v1', $this->gateway->connections[0]['subprotocol']);
        $ops = array_column($this->gateway->connections[0]['commands'], 'op');
        self::assertSame('subscribe', $ops[0]);
        self::assertContains('ping', $ops);
    }

    public function testACloseCodeFromTheServerReachesTheLoop(): void
    {
        $stream = $this->stream('revoked', [Subscription::quotes(['AAPL'])], new StreamOptions());

        try {
            foreach ($stream as $_) {
            }
            self::fail('Expected a StreamException.');
        } catch (StreamException $e) {
            self::assertSame(StopReason::AccessRemoved, $e->reason);
            self::assertSame(4403, $e->closeCode);
        }
    }

    public function testARefusedUpgradeIsAHandshakeFailureWithItsRetryAfter(): void
    {
        $connector = new AmpConnector();

        try {
            $connector->connect($this->gateway->url(), 'busy-1', 'traderspost.v1');
            self::fail('Expected a HandshakeFailed.');
        } catch (HandshakeFailed $e) {
            self::assertSame(503, $e->status);
            self::assertSame(2, $e->retryAfter);
        }

        try {
            $connector->connect($this->gateway->url(), 'refused-1', 'traderspost.v1');
            self::fail('Expected a HandshakeFailed.');
        } catch (HandshakeFailed $e) {
            self::assertSame(401, $e->status);
            self::assertNull($e->retryAfter);
        }
    }

    /** @param list<Subscription> $subscriptions */
    private function stream(string $ticketPrefix, array $subscriptions, StreamOptions $options): Stream
    {
        $count = 0;

        return new Stream(
            function () use ($ticketPrefix, &$count): StreamingSession {
                $session = ObjectSerializer::deserialize(
                    json_decode((string) json_encode([
                        'subprotocol' => 'traderspost.v1',
                        'endpoints' => ['market' => ['url' => $this->gateway->url(), 'ticket' => $ticketPrefix . '-' . ++$count, 'expires_at' => '2026-01-02T15:05:05Z']],
                        'accounts' => [],
                        'limits' => ['max_connections' => 2, 'max_subscriptions' => 25, 'max_symbols' => 100, 'max_message_bytes' => 16384],
                    ])),
                    StreamingSession::class,
                );
                self::assertInstanceOf(StreamingSession::class, $session);

                return $session;
            },
            $subscriptions,
            $options,
            new AmpConnector(),
        );
    }
}
