<?php

declare(strict_types=1);

namespace TradersPost\Tests;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TradersPost\Client;
use TradersPost\Exception\ConfigurationException;
use TradersPost\Exception\TokenProviderException;
use TradersPost\Model\CreateOrderInput;
use TradersPost\Model\OrderSide;
use TradersPost\Model\OrderType;
use TradersPost\Streaming\Message\Quote;
use TradersPost\Streaming\Message\Reconnected;
use TradersPost\Streaming\Message\Reconnecting;
use TradersPost\Streaming\Stream;
use TradersPost\Streaming\Subscription;
use TradersPost\Tests\Streaming\FakeClock;
use TradersPost\Tests\Streaming\FakeConnection;
use TradersPost\Tests\Streaming\FakeConnector;
use TradersPost\Tests\Streaming\LoopGuards;
use TradersPost\Tests\Streaming\SessionServer;

/** A client given a function that returns the current access token, in place of a fixed one. */
final class TokenProviderTest extends TestCase
{
    use LoopGuards;

    private const ACCOUNT = '{"id":"9a4c2e17-3d58-4b60-a1f9-7c0e5d8b3a26","name":"Wage Capital","status":"paid","timezone":"America/New_York","is_active":true}';

    private string|false $env;

    protected function setUp(): void
    {
        $this->env = getenv('TRADERSPOST_TOKEN');
        putenv('TRADERSPOST_TOKEN');
    }

    protected function tearDown(): void
    {
        $this->cancelGuards();
        putenv($this->env === false ? 'TRADERSPOST_TOKEN' : 'TRADERSPOST_TOKEN=' . $this->env);
    }

    public function testTheProviderIsCalledBeforeEveryRequestAndNothingIsCached(): void
    {
        $http  = new StubHttpClient(new Response(200, [], self::ACCOUNT), new Response(200, [], self::ACCOUNT));
        $calls = 0;
        $client = new Client(httpClient: $http, tokenProvider: static function () use (&$calls): string {
            return 'access-' . ++$calls;
        });

        $this->assertSame(0, $calls, 'nothing is asked for before a request');
        $client->account()->get();
        $client->account()->get();

        $this->assertSame(['Bearer access-1', 'Bearer access-2'], array_map(static fn ($r): string => $r->getHeaderLine('Authorization'), $http->requests));
    }

    public function testAProviderWinsOverTheEnvironment(): void
    {
        putenv('TRADERSPOST_TOKEN=from-env');
        $http = new StubHttpClient(new Response(200, [], self::ACCOUNT), new Response(200, [], self::ACCOUNT));

        (new Client(httpClient: $http, tokenProvider: static fn (): string => 'provided'))->account()->get();
        Client::fromEnv(httpClient: $http, tokenProvider: static fn (): string => 'provided')->account()->get();

        $this->assertSame('Bearer provided', $http->requests[0]->getHeaderLine('Authorization'));
        $this->assertSame('Bearer provided', $http->requests[1]->getHeaderLine('Authorization'));
    }

    public function testATokenAndAProviderTogetherAreRefused(): void
    {
        $this->expectException(ConfigurationException::class);

        new Client('fixed', tokenProvider: static fn (): string => 'provided');
    }

    public function testNeitherATokenNorAProviderIsRefused(): void
    {
        $this->expectException(ConfigurationException::class);

        new Client();
    }

    /** @return iterable<string, array{\Closure}> */
    public static function failingProviders(): iterable
    {
        yield 'throws' => [static fn (): string => throw new RuntimeException('the refresh failed')];
        yield 'empty' => [static fn (): string => ''];
        yield 'blank' => [static fn (): string => "  \n"];
        yield 'not a string' => [static fn (): mixed => null];
        yield 'cannot be sent' => [static fn (): string => "SECRET-token\r\nX-Injected: 1"];
        yield 'holds a tab' => [static fn (): string => "SECRET\ttoken"];
    }

    #[DataProvider('failingProviders')]
    public function testAProviderFailureFailsTheCallBeforeAnythingIsSentAndIsNeverUnknown(\Closure $provider): void
    {
        $http   = new StubHttpClient();
        $client = new Client(httpClient: $http, tokenProvider: $provider);

        try {
            $client->orders()->create('account-1', new CreateOrderInput(symbol: 'AAPL', side: OrderSide::BUY, orderType: OrderType::MARKET, quantity: '1'));
            $this->fail('the call should have failed');
        } catch (TokenProviderException $e) {
            $this->assertInstanceOf(ConfigurationException::class, $e);
            $this->assertFalse($e->outcomeUnknown);
            $this->assertStringNotContainsString('SECRET', $e->getMessage());
        }

        $this->assertSame([], $http->requests);
    }

    public function testTheErrorOfTheProviderIsKeptAsTheCause(): void
    {
        $cause  = new RuntimeException('the refresh failed');
        $client = new Client(httpClient: new StubHttpClient(), tokenProvider: static fn () => throw $cause);

        try {
            $client->account()->get();
            $this->fail('the call should have failed');
        } catch (TokenProviderException $e) {
            $this->assertSame($cause, $e->getPrevious());
        }
    }

    public function testAPrintedClientShowsNoToken(): void
    {
        $text = print_r(new Client('SECRET-token', 'https://api.example.test'), true);

        $this->assertStringNotContainsString('SECRET', $text);
        $this->assertStringContainsString('api.example.test', $text);
    }

    public function testAStreamAsksTheProviderForEverySessionAndRetriesItsFailureOnAReconnect(): void
    {
        $sessions = new SessionServer('wss://stream.test/market');
        $sessions->start();
        $connector = new FakeConnector(static function (FakeConnection $c, int $i): void {
            $c->onCommand = static function (array $op, FakeConnection $c) use ($i): void {
                if ($op['op'] === 'subscribe') {
                    $c->serverSend(['type' => 'subscribed', 'id' => $op['id'], 'subscription_id' => 'sub_' . $i, 'channels' => ['quotes'], 'accounts' => []]);
                    $i === 0 ? $c->serverClose(4500) : $c->serverSend(['type' => 'quote', 'data' => ['symbol' => 'AAPL']]);
                }
            };
            $c->serverSend(['type' => 'hello', 'session_id' => 'ses', 'accounts' => [], 'sources' => []]);
        });
        $calls  = 0;
        $client = new Client(baseUrl: $sessions->baseUrl(), tokenProvider: static function () use (&$calls): string {
            if (++$calls === 2) {
                throw new RuntimeException('the refresh failed');
            }

            return 'access-' . $calls;
        });

        try {
            $stream = Stream::open($client, [Subscription::quotes(['AAPL'])], connector: $connector, clock: new FakeClock());
            $this->guard(10.0, $stream->stop(...));
            $reconnected = false;
            $errors      = [];

            foreach ($stream as $message) {
                $reconnected = $reconnected || $message instanceof Reconnected;

                if ($message instanceof Reconnecting && $message->error() !== null) {
                    $errors[] = $message->error()->getPrevious()?->getMessage();
                }

                if ($message instanceof Quote) {
                    break;
                }
            }

            $stream->stop();
            $this->assertTrue($reconnected);
            $this->assertSame(['the refresh failed'], $errors);
            $this->assertSame(['Bearer access-1', 'Bearer access-3'], array_column(array_column($sessions->requests, 'headers'), 'authorization'));
        } finally {
            $sessions->stop();
        }
    }

    public function testAProviderThatFailsOnTheFirstConnectionEndsTheStream(): void
    {
        $client = new Client(baseUrl: 'http://127.0.0.1:1', tokenProvider: static fn () => throw new RuntimeException('signed out'));
        $connector = new FakeConnector(static function (): void {
        });
        $stream = Stream::open($client, [Subscription::quotes(['AAPL'])], connector: $connector, clock: new FakeClock());
        $this->guard(5.0, $stream->stop(...));

        $this->expectException(TokenProviderException::class);

        iterator_to_array($stream->messages(), false);
    }

    public function testAProviderThatFailsAfterAFailedSessionEndsAStreamThatNeverConnected(): void
    {
        $sessions = new SessionServer('wss://stream.test/market');
        $sessions->statuses = [503];
        $sessions->start();
        $calls  = 0;
        $client = new Client(baseUrl: $sessions->baseUrl(), tokenProvider: static function () use (&$calls): string {
            if (++$calls > 1) {
                throw new RuntimeException('signed out');
            }

            return 'access';
        });

        try {
            $connector = new FakeConnector(static function (): void {
            });
            $stream = Stream::open($client, [Subscription::quotes(['AAPL'])], connector: $connector, clock: new FakeClock());
            $this->guard(5.0, $stream->stop(...));

            $this->expectException(TokenProviderException::class);

            iterator_to_array($stream->messages(), false);
        } finally {
            $sessions->stop();
        }
    }
}
