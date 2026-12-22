<?php

declare(strict_types=1);

namespace TradersPost\Tests\Streaming;

use Amp\Cancellation;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use TradersPost\Client;
use TradersPost\Exception\AuthenticationException;
use TradersPost\Streaming\Clock;
use TradersPost\Streaming\Message\Message;
use TradersPost\Streaming\Message\Subscribed;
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

    public function testPingsKeepFlowingWhileTheRenewalsSessionRequestIsPending(): void
    {
        $this->sessions->delays[1] = 0.5; // the renewal's request is slow
        // real time, but for the renewal (ten seconds at the soonest), which this clock makes due after half a second
        $clock = new class () implements Clock {
            public function now(): float
            {
                return microtime(true);
            }

            public function sleep(float $seconds, ?Cancellation $cancellation = null): void
            {
                delay($seconds >= 10.0 ? 0.5 : $seconds, true, $cancellation);
            }
        };
        $stream = $this->stream(new StreamOptions(pingInterval: 0.05), $clock);
        $this->guard(15.0, $stream->stop(...));
        $poll = EventLoop::repeat(0.05, function () use ($stream): void {
            if (isset($this->sessions->requests[1]) && $this->sessions->requests[1]['answered'] > 0.0 && microtime(true) - $this->sessions->requests[1]['answered'] > 0.2) {
                $stream->stop();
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
            if ($command['op'] === 'ping' && $connection['times'][$i] > $request['at'] + 0.1 && $connection['times'][$i] < $request['answered']) {
                ++$pingsWhilePending;
            }

            if ($command['op'] === 'reauthorize') {
                $renewal = $command;
                self::assertGreaterThanOrEqual($request['answered'], $connection['times'][$i]);
            }
        }

        self::assertGreaterThanOrEqual(4, $pingsWhilePending, 'about 8 pings fit in the half second the session call took');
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

    public function testARefusedTokenIsRaisedAsTheClientsException(): void
    {
        $this->sessions->statuses = [401];

        $this->expectException(AuthenticationException::class);

        $this->readUntilSubscribed($this->stream(new StreamOptions()));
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
