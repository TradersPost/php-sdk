<?php

declare(strict_types=1);

namespace TradersPost\Tests\Streaming;

use Amp\Cancellation;
use PHPUnit\Framework\TestCase;
use TradersPost\Exception\InvalidArgumentException;
use TradersPost\Model\StreamingSession;
use TradersPost\ObjectSerializer;
use TradersPost\Streaming\Clock;
use TradersPost\Streaming\Message\ErrorMessage;
use TradersPost\Streaming\Message\Subscribed;
use TradersPost\Streaming\Stream;
use TradersPost\Streaming\StreamOptions;
use TradersPost\Streaming\Subscription;

use function Amp\delay;

/** Against a gateway with the server's own limit on commands: 20 at once, then 10 a second, pings left out. */
final class CommandPacingTest extends TestCase
{
    use LoopGuards;

    private Clock $clock;

    private int $refused = 0;

    protected function setUp(): void
    {
        // a hundred times faster than the wall clock, for the stream and the gateway alike
        $this->clock = new class () implements Clock {
            private readonly int $start;

            public function __construct()
            {
                $this->start = hrtime(true);
            }

            public function now(): float
            {
                return 1_800_000_000.0 + (hrtime(true) - $this->start) / 1e7;
            }

            public function sleep(float $seconds, ?Cancellation $cancellation = null): void
            {
                delay(max(0.0, $seconds) / 100, true, $cancellation);
            }
        };
    }

    protected function tearDown(): void
    {
        $this->cancelGuards();
        delay(0.01);
    }

    public function testAHundredSubscriptionsAreSentAtTheGatewaysPaceAndAgainAfterAReconnect(): void
    {
        foreach ([25, 100] as $count) {
            $this->refused = 0;
            $connector = $this->gateway();
            $stream = $this->stream($count, $connector);
            $accepted = 0;
            $this->guard(5.0, $stream->stop(...));

            foreach ($stream as $message) {
                self::assertNotInstanceOf(ErrorMessage::class, $message);

                if ($message instanceof Subscribed && ++$accepted === $count) {
                    if (count($connector->connections) === 2) {
                        break;
                    }

                    $accepted = 0;
                    $connector->connections[0]->serverClose(1012);
                }
            }

            self::assertSame(0, $this->refused);
            self::assertSame($count, $accepted);
        }
    }

    public function testManyWithdrawnAtOnceStayWithinTheLimitAndOneNeverWrittenNeedsNoCommand(): void
    {
        $connector = $this->gateway();
        $stream = $this->stream(25, $connector);
        $accepted = 0;
        $this->guard(5.0, $stream->stop(...));

        foreach ($stream as $message) {
            if ($message instanceof Subscribed && ++$accepted === 1) {
                $stream->unsubscribe('s25'); // still waiting to be written
            }

            if ($accepted === 18) {
                for ($i = 1; $i <= 18; ++$i) {
                    $stream->unsubscribe('s' . $i);
                }

                $this->guard(0.1, $stream->stop(...));
                $accepted = 100;
            }
        }

        $sent = $connector->connections[0]->sent;
        $ids = array_column(array_filter($sent, static fn (array $c): bool => $c['op'] === 'subscribe'), 'id');

        self::assertSame(0, $this->refused);
        self::assertNotContains('s25', $ids);
        self::assertCount(18, array_filter($sent, static fn (array $c): bool => $c['op'] === 'unsubscribe'));
    }

    public function testEndingTheStreamDropsTheCommandsThatWait(): void
    {
        $connector = $this->gateway();
        $stream = $this->stream(100, $connector);

        foreach ($stream as $message) {
            if ($message instanceof Subscribed) {
                break;
            }
        }

        delay(0.1);

        self::assertLessThan(20, count($connector->connections[0]->sent));
    }

    public function testASubscriptionThatCannotBeEncodedIsRefusedWhenItIsMade(): void
    {
        $stream = $this->stream(25, $this->gateway());

        foreach ([static fn () => Subscription::quotes(["A\xff"]), static fn () => Subscription::orders(["\xff"])] as $make) {
            try {
                $stream->subscribe($make());
                $this->fail('accepted');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('UTF-8', $e->getMessage());
            }
        }
    }

    public function testAFailureToWriteACommandThatWaitedEndsTheStreamWithIt(): void
    {
        $connector = new FakeConnector(function (FakeConnection $c): void {
            $c->onCommand = static function (array $op, FakeConnection $c): void {
                if (($op['id'] ?? '') === 's17') {
                    throw new \RuntimeException('the socket library failed');
                }

                if ($op['op'] === 'subscribe') {
                    $c->serverSend(['type' => 'subscribed', 'id' => $op['id'], 'subscription_id' => 'sub_' . $op['id'], 'channels' => ['quotes'], 'accounts' => []]);
                }
            };
            $c->serverSend(['type' => 'hello', 'session_id' => 'ses_fake']);
        });
        $stream = $this->stream(25, $connector);
        $this->guard(2.0, $stream->stop(...));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('the socket library failed');

        iterator_to_array($stream->messages(), false);
    }

    private function stream(int $count, FakeConnector $connector): Stream
    {
        $session = ObjectSerializer::deserialize((object) ['subprotocol' => 'traderspost.v1', 'endpoints' => (object) ['market' => (object) ['url' => 'wss://s.test', 'ticket' => 't']]], StreamingSession::class);
        \assert($session instanceof StreamingSession);

        return new Stream(
            static fn (): StreamingSession => $session,
            array_map(static fn (int $i): Subscription => Subscription::quotes(['S' . $i]), range(1, $count)),
            new StreamOptions(silenceTimeout: 1e9, random: static fn (): float => 0.0),
            $connector,
            $this->clock,
        );
    }

    private function gateway(): FakeConnector
    {
        return new FakeConnector(function (FakeConnection $c): void {
            $allowance = 20.0;
            $at = $this->clock->now();
            $c->onCommand = function (array $op, FakeConnection $c) use (&$allowance, &$at): void {
                if ($op['op'] === 'ping') {
                    return;
                }

                $now = $this->clock->now();
                $allowance = min(20.0, $allowance + ($now - $at) * 10);
                $at = $now;

                if ($allowance < 1) {
                    ++$this->refused;
                    $c->serverSend(['type' => 'error', 'id' => $op['id'], 'code' => 'limit_exceeded']);

                    return;
                }

                --$allowance;

                if ($op['op'] === 'subscribe') {
                    $c->serverSend(['type' => 'subscribed', 'id' => $op['id'], 'subscription_id' => 'sub_' . $op['id'], 'channels' => ['quotes'], 'accounts' => []]);
                }
            };
            $c->serverSend(['type' => 'hello', 'session_id' => 'ses_fake']);
        });
    }
}
