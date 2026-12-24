<?php

declare(strict_types=1);

namespace TradersPost\Tests\Streaming;

use Amp\Cancellation;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use TradersPost\Client;
use TradersPost\Exception\ApiErrorException;
use TradersPost\Exception\AuthenticationException;
use TradersPost\Exception\ConnectionException;
use TradersPost\Streaming\Clock;
use TradersPost\Streaming\Message\Message;
use TradersPost\Streaming\Message\Subscribed;
use TradersPost\Streaming\SessionOpener;
use TradersPost\Streaming\Stream;
use TradersPost\Streaming\StreamOptions;
use TradersPost\Streaming\Subscription;

use function Amp\delay;

/** The session call of a stream, against a local HTTP server and the loopback gateway: it must not stop the loop, and it follows the client's rules. */
final class SessionOpenerTest extends TestCase
{
    use LoopGuards;

    private AmpGateway $gateway;

    private SessionServer $sessions;

    protected function setUp(): void
    {
        $this->gateway = new AmpGateway();
        $this->gateway->start();
        $this->sessions = new SessionServer($this->gateway->url());
        $this->sessions->start();
    }

    protected function tearDown(): void
    {
        $this->cancelGuards();
        $this->sessions->stop();
        $this->gateway->stop();
    }

    public function testATokenThatArrivesAfterTheCancellationOpensNoSession(): void
    {
        $cancel = new \Amp\DeferredCancellation();
        $client = new Client(baseUrl: 'http://127.0.0.1:1', tokenProvider: static function () use ($cancel): string {
            $cancel->cancel(); // as a stop while the provider waited

            return 'token';
        });
        $http = (new \Amp\Http\Client\HttpClientBuilder())->intercept(new class () implements \Amp\Http\Client\ApplicationInterceptor {
            public function request(\Amp\Http\Client\Request $request, Cancellation $cancellation, \Amp\Http\Client\DelegateHttpClient $httpClient): \Amp\Http\Client\Response
            {
                throw new \LogicException('a request was made');
            }
        })->build();

        $this->expectException(\Amp\CancelledException::class);

        (new SessionOpener($client->streamingSession(), $http))->open($cancel->getCancellation());
    }

    public function testPingsKeepFlowingWhileTheRenewalsSessionRequestIsPending(): void
    {
        $this->sessions->delays[1] = 0.3; // the renewal's request is slow
        // real time, but for the renewal (ten seconds at the soonest), which this clock makes due after a tenth of a second
        $clock = new class () implements Clock {
            public function now(): float
            {
                return microtime(true);
            }

            public function sleep(float $seconds, ?Cancellation $cancellation = null): void
            {
                delay($seconds >= 10.0 ? 0.1 : $seconds, true, $cancellation);
            }
        };
        $stream = $this->stream(new StreamOptions(pingInterval: 0.03), $clock);
        $this->guard(15.0, $stream->stop(...));
        $poll = EventLoop::repeat(0.01, function () use ($stream): void {
            if (in_array('reauthorize', array_column($this->gateway->connections[0]['commands'] ?? [], 'op'), true)) {
                $stream->stop(); // the gateway has the renewal
            }
        });
        $this->guards[] = $poll; // a failed assertion must not leave it running

        foreach ($stream as $_) {
        }

        EventLoop::cancel($poll);

        $request = $this->sessions->requests[1];
        $connection = $this->gateway->connections[0];
        $pingsWhilePending = 0;
        $renewal = null;

        foreach ($connection['commands'] as $i => $command) {
            if ($command['op'] === 'ping' && $connection['times'][$i] > $request['at'] + 0.05 && $connection['times'][$i] < $request['answered']) {
                ++$pingsWhilePending;
            }

            if ($command['op'] === 'reauthorize') {
                $renewal = $command;
                self::assertGreaterThanOrEqual($request['answered'], $connection['times'][$i]);
            }
        }

        self::assertGreaterThanOrEqual(4, $pingsWhilePending, 'about 8 pings fit in the 0.3 seconds the session call took');
        self::assertNotNull($renewal);
        self::assertSame('ok-2', $renewal['ticket']);
        self::assertCount(1, $this->gateway->connections, 'renewed on the same socket');
    }

    public function testItSendsTheClientsTokenAndUserAgentAndAnIdempotencyKeyOfItsOwnForEverySession(): void
    {
        $this->sessions->statuses = [429];
        $this->sessions->headers = [0 => ['retry-after' => '0']];
        $clock = new FakeClock(1_000_000.0);

        $this->readUntilSubscribed($this->stream($this->virtualTime(), $clock));

        self::assertCount(2, $this->sessions->requests, 'a 429, then the session the stream opened after its back-off: the call itself does not retry');
        [$first, $second] = $this->sessions->requests;
        self::assertSame('Bearer secret-token', $first['headers']['authorization']);
        self::assertStringContainsString(Client::VERSION, $first['headers']['user-agent']);
        self::assertStringContainsString('suffix/1', $first['headers']['user-agent']);
        self::assertSame('application/json', $first['headers']['content-type']);
        self::assertSame('{}', $first['body']);
        self::assertNotSame('', $first['headers']['idempotency-key']);
        self::assertNotSame($first['headers']['idempotency-key'], $second['headers']['idempotency-key']);
        self::assertSame('ok-2', $this->gateway->connections[0]['ticket'], 'the ticket of the answer that succeeded');
    }

    public function testAnAnswerThatMayHaveBeenAppliedIsNotSentAgainByTheCall(): void
    {
        $this->sessions->statuses = [503]; // no Retry-After: the outcome is unknown
        $clock = new FakeClock(1_000_000.0);

        $this->readUntilSubscribed($this->stream($this->virtualTime(), $clock));

        // the call itself did not retry: the stream's own back-off opened a second session, under a new key, after one to two seconds
        self::assertCount(2, $this->sessions->requests);
        self::assertNotSame($this->sessions->requests[0]['headers']['idempotency-key'], $this->sessions->requests[1]['headers']['idempotency-key']);
        $backoffs = array_values(array_filter($clock->backoffs(), static fn (float $s): bool => $s > 0.0)); // the renewal timer's zero wait is not one
        self::assertGreaterThanOrEqual(1, count($backoffs), 'the stream\'s back-off');
        self::assertGreaterThanOrEqual(1.0, $backoffs[0]);
        self::assertLessThan(2.0, $backoffs[0]);
    }

    public function testARedirectOfTheSessionCallIsNotFollowed(): void
    {
        $this->sessions->statuses = [307];
        $this->sessions->headers = [['location' => $this->sessions->baseUrl() . '/v1/streaming/sessions']];
        $clock = new FakeClock(1_000_000.0);

        $this->readUntilSubscribed($this->stream($this->virtualTime(), $clock));

        // the second request is the back-off's new session, under a new key, not the redirect of the first
        self::assertCount(2, $this->sessions->requests);
        self::assertNotSame($this->sessions->requests[0]['headers']['idempotency-key'], $this->sessions->requests[1]['headers']['idempotency-key']);
        self::assertNotSame([], array_filter($clock->backoffs(), static fn (float $s): bool => $s >= 1.0));
    }

    public function testARefusedTokenIsRaisedAsTheClientsException(): void
    {
        $this->sessions->statuses = [401];

        $this->expectException(AuthenticationException::class);

        $this->readUntilSubscribed($this->stream(new StreamOptions()));
    }

    /** @return iterable<string, array{string}> */
    public static function unreadableBodies(): iterable
    {
        yield 'cut short' => ["HTTP/1.1 201 Created\r\nContent-Type: application/json\r\nContent-Length: 500\r\n\r\n{\"sub"];
        yield 'over a mebibyte' => ["HTTP/1.1 201 Created\r\nContent-Type: application/json\r\nContent-Length: 2097152\r\n\r\n" . str_repeat(' ', 2097152)];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unreadableBodies')]
    public function testASessionBodyThatCannotBeReadIsAConnectionExceptionSoTheStreamTriesAgain(string $answer): void
    {
        $server = \Amp\Socket\listen('127.0.0.1:0');
        \Amp\async(static function () use ($server, $answer): void {
            $socket = $server->accept();
            \assert($socket !== null);
            $socket->read();

            try {
                $socket->write($answer);
            } catch (\Amp\ByteStream\StreamException) {
                // the client gave up on an answer that is too large
            }

            $socket->close();
        })->ignore();
        $settings = (new Client('secret-token', baseUrl: 'http://127.0.0.1:' . $server->getAddress()->getPort()))->streamingSession();

        try {
            (new SessionOpener($settings))->open();
            self::fail('Expected a ConnectionException.');
        } catch (ConnectionException $e) {
            self::assertTrue($e->outcomeUnknown);
            self::assertNotNull($e->idempotencyKey);
        } finally {
            $server->close();
        }
    }

    public function testOnlyTheOpenersOwnClientCanSayTheSessionCallWasNotSent(): void
    {
        // a client you give may retry: its refusal says nothing about an earlier attempt
        $http = (new \Amp\Http\Client\HttpClientBuilder())->retry(0)->intercept(new class () implements \Amp\Http\Client\ApplicationInterceptor {
            public function request(\Amp\Http\Client\Request $request, Cancellation $cancellation, \Amp\Http\Client\DelegateHttpClient $httpClient): \Amp\Http\Client\Response
            {
                throw new \Amp\Http\Client\SocketException('refused', 0, new \Amp\Socket\ConnectException('refused'));
            }
        })->build();
        $settings = (new Client('secret-token', baseUrl: 'http://127.0.0.1:1'))->streamingSession();

        foreach ([[new SessionOpener($settings, $http), false], [new SessionOpener($settings), true]] as [$opener, $notSent]) {
            try {
                $opener->open();
                self::fail('Expected a ConnectionException.');
            } catch (ConnectionException $e) {
                self::assertSame($notSent, $e->isRetryable());
                self::assertSame(! $notSent, $e->outcomeUnknown);
            }
        }
    }

    public function testASessionAnswerOfTheWrongShapeKeepsTheRequestIdAndTheHeaders(): void
    {
        foreach (['{"subprotocol":{}}', '[]'] as $body) {
            $server = \Amp\Socket\listen('127.0.0.1:0');
            \Amp\async(static function () use ($server, $body): void {
                $socket = $server->accept();
                \assert($socket !== null);
                $socket->read();
                $socket->write("HTTP/1.1 201 Created\r\nContent-Type: application/json\r\nX-Request-Id: req-1\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
                $socket->close();
            })->ignore();
            $settings = (new Client('secret-token', baseUrl: 'http://127.0.0.1:' . $server->getAddress()->getPort()))->streamingSession();

            try {
                (new SessionOpener($settings))->open();
                self::fail('Expected an ApiErrorException.');
            } catch (ApiErrorException $e) {
                self::assertSame('req-1', $e->requestId);
                self::assertSame(['req-1'], array_change_key_case($e->headers)['x-request-id'] ?? null);
                self::assertTrue($e->outcomeUnknown);
            } finally {
                $server->close();
            }
        }
    }

    private function stream(StreamOptions $options, ?Clock $clock = null): Stream
    {
        $client = new Client('secret-token', baseUrl: $this->sessions->baseUrl(), userAgentSuffix: 'suffix/1');

        return Stream::open($client, [Subscription::quotes(['AAPL'])], $options, clock: $clock);
    }

    /** Options whose timers (ping, silence, renewal) never fire under a `FakeClock(1_000_000.0)`: only the stream's back-offs are sleeps. */
    private function virtualTime(): StreamOptions
    {
        return new StreamOptions(pingInterval: 1_000_000.0, silenceTimeout: 1.0e9, renewLead: 0.0);
    }

    private function readUntilSubscribed(Stream $stream): void
    {
        $this->guard(10.0, $stream->stop(...));

        try {
            foreach ($stream as $message) {
                if ($message instanceof Subscribed) {
                    break;
                }
            }
        } finally {
            $stream->stop();
        }
    }
}
