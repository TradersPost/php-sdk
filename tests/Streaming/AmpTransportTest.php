<?php

declare(strict_types=1);

namespace TradersPost\Tests\Streaming;

use Amp\Cancellation;
use Amp\Dns\DnsException;
use Amp\Dns\DnsResolver;
use Amp\Http\Client\Request;
use Amp\Http\Client\SocketException;
use Amp\Socket\ConnectContext;
use Amp\Socket\ConnectException;
use Amp\Socket\Socket;
use Amp\Socket\SocketAddress;
use Amp\Socket\SocketConnector;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use TradersPost\Client;
use TradersPost\Exception\ConnectionException;
use TradersPost\Model\StreamingSession;
use TradersPost\Streaming\AmpTls;
use TradersPost\Streaming\SessionOpener;
use TradersPost\ObjectSerializer;
use TradersPost\Tests\Dumps;
use TradersPost\Streaming\Message\Reconnecting;
use TradersPost\Streaming\ConnectFailed;
use TradersPost\Streaming\AmpConnector;
use TradersPost\Streaming\Clock;
use TradersPost\Streaming\HandshakeFailed;
use TradersPost\Streaming\Message\Message;
use TradersPost\Streaming\Message\Quote;
use TradersPost\Streaming\Message\StateMessage;
use TradersPost\Streaming\StopReason;
use TradersPost\Streaming\Stream;
use TradersPost\Streaming\StreamException;
use TradersPost\Streaming\StreamOptions;
use TradersPost\Streaming\Subscription;

use function Amp\Dns\dnsResolver;
use function Amp\Socket\socketConnector;

/** The default transport (amphp/websocket-client) against a real WebSocket server on the loopback interface. */
final class AmpTransportTest extends TestCase
{
    use LoopGuards;

    private AmpGateway $gateway;

    protected function setUp(): void
    {
        $this->gateway = new AmpGateway();
        $this->gateway->start();
    }

    protected function tearDown(): void
    {
        $this->cancelGuards();
        $this->gateway->stop();
    }

    public function testTheHandshakeCarriesTheBearerTicketAndTheSubprotocolAndMessagesFlowBothWays(): void
    {
        $stream = $this->stream('ok', [Subscription::quotes(['AAPL'])], new StreamOptions(pingInterval: 0.05));
        $this->guard(10.0, $stream->stop(...));
        $types = [];
        $quote = null;

        foreach ($stream as $message) {
            if (!$message instanceof StateMessage) {
                $types[] = $message->type();
            }

            if ($message instanceof Quote) {
                $quote = $message;
                $this->guard(0.2, $stream->stop(...)); // long enough for a ping to be answered
            }
        }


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

    public function testARefusedUpgradeReadsARetryAfterThatIsADate(): void
    {
        try {
            (new AmpConnector())->connect($this->gateway->url(), 'dated-1', 'traderspost.v1');
            self::fail('Expected a HandshakeFailed.');
        } catch (HandshakeFailed $e) {
            self::assertEqualsWithDelta(120, $e->retryAfter, 5);
        }
    }

    public function testASocketThatDropsInsideAFragmentedMessageEndsTheConnectionAndNothingIsThrown(): void
    {
        $server = \Amp\Socket\listen('127.0.0.1:0');
        \Amp\async(static function () use ($server): void {
            $socket = $server->accept();
            \assert($socket !== null);
            $head = '';

            while (!str_contains($head, "\r\n\r\n") && ($chunk = $socket->read()) !== null) {
                $head .= $chunk;
            }

            preg_match('/sec-websocket-key: *(\S+)/i', $head, $key);
            $accept = base64_encode(sha1($key[1] . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
            $socket->write("HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: {$accept}\r\n\r\n");
            $socket->write("\x01\x08{\"type\":"); // a text frame that is not the last one of its message
            \Amp\delay(0.05);
            $socket->close();
        })->ignore();

        $connection = (new AmpConnector())->connect('ws://127.0.0.1:' . $server->getAddress()->getPort() . '/stream/market', 'ok-1', 'traderspost.v1');

        self::assertNull($connection->receive(), 'the loop reconnects when a connection ends');
        self::assertSame(1006, $connection->closeCode());
        $server->close();
    }

    public function testTheHttpClientGivenToTheConnectorMakesTheUpgradeRequest(): void
    {
        $seen = [];
        $http = (new \Amp\Http\Client\HttpClientBuilder())
            ->intercept(new class ($seen) implements \Amp\Http\Client\ApplicationInterceptor {
                /** @param list<string> $seen */
                public function __construct(private array &$seen)
                {
                }

                public function request(\Amp\Http\Client\Request $request, \Amp\Cancellation $cancellation, \Amp\Http\Client\DelegateHttpClient $httpClient): \Amp\Http\Client\Response
                {
                    $this->seen[] = (string) $request->getUri();

                    return $httpClient->request($request, $cancellation);
                }
            })
            ->build();

        $connection = (new AmpConnector(httpClient: $http))->connect($this->gateway->url(), 'ok-1', 'traderspost.v1');
        self::assertNotNull($connection->receive()); // the hello: a close waits for the peer's close frame, which is read behind it
        $connection->close(1000);

        self::assertSame([str_replace('ws://', 'http://', $this->gateway->url())], $seen, 'the TLS context and proxy of that client are the ones of the socket');
    }

    public function testAGatewayUrlSendsTheSocketsToAnotherHostThanTheOneTheSessionNames(): void
    {
        $stream = $this->stream('ok', [Subscription::quotes(['AAPL'])], new StreamOptions(gatewayUrl: 'http://127.0.0.1:' . $this->gateway->port), 'ws://unreachable.invalid/stream/market');
        $this->guard(10.0, $stream->stop(...));

        foreach ($stream as $message) {
            if ($message instanceof Quote) {
                $stream->stop();
            }
        }


        self::assertSame('ok-1', $this->gateway->connections[0]['ticket']);
    }

    /** @return iterable<string, array{Closure(): mixed}> */
    public static function ownClients(): iterable
    {
        yield 'the WebSocket upgrade' => [static fn () => (new AmpConnector())->connect('ws://gateway.invalid/stream', 'ok-1', 'traderspost.v1')];
        yield 'the session call' => [static fn () => (new SessionOpener((new Client('token', baseUrl: 'https://api.invalid'))->streamingSession()))->open()];
        yield 'the client of a private CA' => [static fn () => AmpTls::trusting(__FILE__)->request(new Request('https://gateway.invalid/'))];
    }

    /** @param Closure(): mixed $connect */
    #[DataProvider('ownClients')]
    public function testAFailureToConnectIsRaisedAfterOneAttempt(Closure $connect): void
    {
        // every attempt looks the name up first, so the lookups count the attempts
        $resolver = new class () implements DnsResolver {
            public int $lookups = 0;

            public function resolve(string $name, ?int $typeRestriction = null, ?Cancellation $cancellation = null): array
            {
                ++$this->lookups;

                throw new DnsException('no such host');
            }

            public function query(string $name, int $type, ?Cancellation $cancellation = null): array
            {
                return $this->resolve($name);
            }
        };
        $before = dnsResolver();
        dnsResolver($resolver);

        try {
            $connect();
            self::fail('Expected the connection to fail.');
        } catch (ConnectFailed | ConnectionException | SocketException) {
            self::assertSame(1, $resolver->lookups);
        } finally {
            dnsResolver($before);
        }
    }

    public function testAConnectorTheApplicationSetStillMakesTheConnection(): void
    {
        $own = new class () implements SocketConnector {
            /** @var list<string> */
            public array $asked = [];

            public function connect(SocketAddress|string $uri, ?ConnectContext $context = null, ?Cancellation $cancellation = null): Socket
            {
                $this->asked[] = (string) $uri;

                throw new ConnectException('the proxy says no');
            }
        };
        $before = socketConnector();
        socketConnector($own);

        try {
            (new AmpConnector())->connect('ws://gateway.invalid/stream', 'ok-1', 'traderspost.v1');
            self::fail('Expected a ConnectFailed.');
        } catch (ConnectFailed) {
            self::assertSame(['tcp://gateway.invalid:80'], $own->asked);
        } finally {
            socketConnector($before);
        }
    }

    public function testARefusedHandshakeCarriesTheTicketNowhere(): void
    {
        if (PHP_VERSION_ID < 80200) {
            self::markTestSkipped('PHP 8.1 has no #[\\SensitiveParameter]: a trace shows the arguments of `connect()`.');
        }

        $connector = new AmpConnector();

        foreach ([[$this->gateway->url(), 'refused-secret-ticket'], ['ws://127.0.0.1:1/stream', 'unreachable-secret-ticket']] as [$url, $ticket]) {
            try {
                $connector->connect($url, $ticket, 'traderspost.v1');
                self::fail('Expected the connection to fail.');
            } catch (HandshakeFailed | ConnectFailed $e) {
                self::assertStringNotContainsString('secret-ticket', Dumps::of($e));
            }
        }
    }

    public function testAStreamEndedByARefusedHandshakeCarriesTheTicketNowhere(): void
    {
        if (PHP_VERSION_ID < 80200) {
            self::markTestSkipped('PHP 8.1 has no #[\\SensitiveParameter]: a trace shows the arguments of `connect()`.');
        }

        $stream = $this->stream('refused-secret-ticket', [Subscription::quotes(['AAPL'])], new StreamOptions(maxAttempts: 1), clock: new FakeClock()); // the back-off takes no time
        $this->guard(10.0, $stream->stop(...));
        $seen = '';

        try {
            foreach ($stream as $message) {
                $seen .= $message instanceof Reconnecting && $message->error() !== null ? Dumps::of($message->error()) : '';
            }
            self::fail('The iteration should have thrown.');
        } catch (StreamException $e) {
            self::assertStringNotContainsString('refused-secret-ticket', $seen . Dumps::of($e));
        }
    }

    /** @param list<Subscription> $subscriptions */
    private function stream(string $ticketPrefix, array $subscriptions, StreamOptions $options, ?string $url = null, ?Clock $clock = null): Stream
    {
        $count = 0;

        return new Stream(
            function () use ($ticketPrefix, &$count, $url): StreamingSession {
                $session = ObjectSerializer::deserialize(
                    json_decode((string) json_encode([
                        'subprotocol' => 'traderspost.v1',
                        'endpoints' => ['market' => ['url' => $url ?? $this->gateway->url(), 'ticket' => $ticketPrefix . '-' . ++$count, 'expires_at' => '2026-01-02T15:05:05Z']],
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
            $clock,
        );
    }
}
