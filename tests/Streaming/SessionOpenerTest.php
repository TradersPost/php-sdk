<?php

declare(strict_types=1);

namespace TradersPost\Tests\Streaming;

use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use TradersPost\Client;
use TradersPost\Exception\AuthenticationException;
use TradersPost\Streaming\Message\Message;
use TradersPost\Streaming\Message\Subscribed;
use TradersPost\Streaming\Stream;
use TradersPost\Streaming\StreamOptions;
use TradersPost\Streaming\Subscription;

/** The session call of a stream, against a local HTTP server and the loopback gateway: it must not stop the loop, and it follows the client's rules. */
final class SessionOpenerTest extends TestCase
{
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
        $this->sessions->stop();
        $this->gateway->stop();
    }

    public function testPingsKeepFlowingWhileTheRenewalsSessionRequestIsPending(): void
    {
        $this->sessions->delays[1] = 1.0; // the renewal's request is slow
        $stream = $this->stream(new StreamOptions(pingInterval: 0.05, renewLead: 899.5));
        $guard = EventLoop::delay(15.0, $stream->stop(...));
        $poll = EventLoop::repeat(0.05, function () use ($stream): void {
            if (isset($this->sessions->requests[1]) && $this->sessions->requests[1]['answered'] > 0.0 && microtime(true) - $this->sessions->requests[1]['answered'] > 0.2) {
                $stream->stop();
            }
        });

        foreach ($stream as $_) {
        }

        EventLoop::cancel($guard);
        EventLoop::cancel($poll);

        $request = $this->sessions->requests[1];
        $connection = $this->gateway->connections[0];
        $pingsWhilePending = 0;
        $renewal = null;

        foreach ($connection['commands'] as $i => $command) {
            if ($command['op'] === 'ping' && $connection['times'][$i] > $request['at'] + 0.1 && $connection['times'][$i] < $request['answered']) {
                ++$pingsWhilePending;
            }

            if ($command['op'] === 'reauthorize') {
                $renewal = $command;
                self::assertGreaterThanOrEqual($request['answered'], $connection['times'][$i]);
            }
        }

        self::assertGreaterThanOrEqual(8, $pingsWhilePending, 'about 18 pings fit in the 1 second the session call took');
        self::assertNotNull($renewal);
        self::assertSame('ok-2', $renewal['ticket']);
        self::assertCount(1, $this->gateway->connections, 'renewed on the same socket');
    }

    public function testItSendsTheClientsTokenUserAgentAndOneIdempotencyKeyForEveryTry(): void
    {
        $this->sessions->statuses = [429];
        $this->sessions->headers = [0 => ['retry-after' => '0']];
        $stream = $this->stream(new StreamOptions());

        $this->readUntilSubscribed($stream);

        self::assertCount(2, $this->sessions->requests, 'one 429, then the retry');
        [$first, $second] = $this->sessions->requests;
        self::assertSame('Bearer secret-token', $first['headers']['authorization']);
        self::assertStringContainsString(Client::VERSION, $first['headers']['user-agent']);
        self::assertStringContainsString('suffix/1', $first['headers']['user-agent']);
        self::assertSame('application/json', $first['headers']['content-type']);
        self::assertSame('{}', $first['body']);
        self::assertNotSame('', $first['headers']['idempotency-key']);
        self::assertSame($first['headers']['idempotency-key'], $second['headers']['idempotency-key']);
        self::assertSame('ok-2', $this->gateway->connections[0]['ticket'], 'the ticket of the answer that succeeded');
    }

    public function testAnAnswerThatMayHaveBeenAppliedIsNotSentAgainByTheCall(): void
    {
        $this->sessions->statuses = [503]; // no Retry-After: the outcome is unknown
        $client = new Client('secret-token', baseUrl: $this->sessions->baseUrl());

        $this->readUntilSubscribed(Stream::open($client, [Subscription::quotes(['AAPL'])], new StreamOptions()));

        // the call itself did not retry: the stream's own back-off opened a second session, under a new key, after about a second
        self::assertCount(2, $this->sessions->requests);
        self::assertNotSame($this->sessions->requests[0]['headers']['idempotency-key'], $this->sessions->requests[1]['headers']['idempotency-key']);
    }

    public function testARefusedTokenIsRaisedAsTheClientsException(): void
    {
        $this->sessions->statuses = [401];

        $this->expectException(AuthenticationException::class);

        $this->readUntilSubscribed($this->stream(new StreamOptions()));
    }

    private function stream(StreamOptions $options): Stream
    {
        $client = new Client('secret-token', baseUrl: $this->sessions->baseUrl(), userAgentSuffix: 'suffix/1');

        return Stream::open($client, [Subscription::quotes(['AAPL'])], $options);
    }

    private function readUntilSubscribed(Stream $stream): void
    {
        $guard = EventLoop::delay(10.0, $stream->stop(...));

        try {
            foreach ($stream as $message) {
                if ($message instanceof Subscribed) {
                    break;
                }
            }
        } finally {
            EventLoop::cancel($guard);
            $stream->stop();
        }
    }
}
