<?php

declare(strict_types=1);

namespace TradersPost\Tests;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TradersPost\Client;
use TradersPost\Exception\ApiErrorException;
use TradersPost\Exception\InvalidArgumentException;
use TradersPost\Exception\TradersPostException;
use TradersPost\Model\CreateOrderInput;
use TradersPost\Model\OrderSide;
use TradersPost\Model\OrderType;
use TradersPost\RequestOptions;
use TradersPost\Streaming\Backoff;
use TradersPost\Streaming\StreamOptions;

/** What every SDK of the nine does the same way, pinned from the client down to the request that was sent. */
final class OneRuleTest extends TestCase
{
    private static function order(): CreateOrderInput
    {
        return new CreateOrderInput(symbol: 'AAPL', side: OrderSide::BUY, orderType: OrderType::MARKET, quantity: '1');
    }

    /** @param array<string, string> $headers */
    private static function failure(callable $call, int $status, array $headers = [], string $body = '{}'): ApiErrorException
    {
        $http = new StubHttpClient(new Response($status, $headers, $body));

        try {
            $call(new Client('token', httpClient: $http));
        } catch (ApiErrorException $e) {
            self::assertCount(1, $http->requests, 'one call is one request');

            return $e;
        }

        self::fail('the call should have failed');
    }

    public function testAPlain500OnAnOrderWriteIsOutcomeUnknown(): void
    {
        $e = self::failure(static fn (Client $c) => $c->orders()->create('account-1', self::order()), 500);

        $this->assertTrue($e->outcomeUnknown);
        $this->assertFalse($e->isRetryable());
    }

    public function testAPlain500OnAWriteThatIsNotAnOrderIsNotOutcomeUnknown(): void
    {
        $e = self::failure(static fn (Client $c) => $c->strategies()->enable('strategy-1'), 500);

        $this->assertFalse($e->outcomeUnknown);
        $this->assertFalse($e->isRetryable());
    }

    public function testABare503OnAWriteIsOutcomeUnknown(): void
    {
        $e = self::failure(static fn (Client $c) => $c->strategies()->enable('strategy-1'), 503);

        $this->assertTrue($e->outcomeUnknown);
        $this->assertFalse($e->isRetryable());
    }

    public function testA503WithRetryAfterOnAWriteThatIsNotAnOrderIsRetryableAndNotUnknown(): void
    {
        $e = self::failure(static fn (Client $c) => $c->strategies()->enable('strategy-1'), 503, ['Retry-After' => '2']);

        $this->assertTrue($e->isRetryable());
        $this->assertFalse($e->outcomeUnknown);
    }

    /** @return iterable<string, array{\Closure(Client): mixed, int}> */
    public static function saidUnknown(): iterable
    {
        foreach ([400, 409, 422, 429, 500, 503] as $status) {
            yield 'a write answered ' . $status => [static fn (Client $c) => $c->strategies()->enable('strategy-1'), $status];
        }
    }

    #[DataProvider('saidUnknown')]
    public function testAnAnswerThatSaysTheOutcomeIsUnknownIsBelievedOnAnyStatus(\Closure $call, int $status): void
    {
        $e = self::failure($call, $status, ['Retry-After' => '1'], '{"outcome_unknown":true}');

        $this->assertTrue($e->outcomeUnknown);
        $this->assertFalse($e->isRetryable());
    }

    /** @return iterable<string, array{int, string}> */
    public static function previews(): iterable
    {
        yield 'a broker that failed' => [502, '{}'];
        yield 'a body that says unknown' => [422, '{"outcome_unknown":true}'];
        yield 'a plain 500' => [500, '{}'];
    }

    #[DataProvider('previews')]
    public function testAPreviewIsNeverOutcomeUnknown(int $status, string $body): void
    {
        $e = self::failure(static fn (Client $c) => $c->orders()->previewCreate('account-1', self::order()), $status, body: $body);

        $this->assertFalse($e->outcomeUnknown);
    }

    public function testAPreviewThatLosesItsConnectionIsNotOutcomeUnknown(): void
    {
        $http = new StubHttpClient(new class ('reset') extends \RuntimeException implements \Psr\Http\Client\ClientExceptionInterface {
        });

        try {
            (new Client('token', httpClient: $http))->orders()->previewCreate('account-1', self::order());
            $this->fail('the call should have failed');
        } catch (TradersPostException $e) {
            $this->assertFalse($e->outcomeUnknown);
        }
    }

    /** @return iterable<string, array{\Closure(Client): mixed}> */
    public static function emptyIds(): iterable
    {
        yield 'a read' => [static fn (Client $c) => $c->orders()->get('account-1', '')];
        yield 'a cancel' => [static fn (Client $c) => $c->orders()->cancel('account-1', '')];
        yield 'a blank account' => [static fn (Client $c) => $c->orders()->cancelAll('')];
    }

    #[DataProvider('emptyIds')]
    public function testAnEmptyPathIdIsRefusedBeforeAnythingIsSent(\Closure $call): void
    {
        $http = new StubHttpClient();

        try {
            $call(new Client('token', httpClient: $http));
            $this->fail('the call should have been refused');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('empty', $e->getMessage());
        }

        $this->assertSame([], $http->requests);
    }

    public function testARefusedArgumentIsNamedAsThePublicMethodNamesIt(): void
    {
        try {
            (new Client('token', httpClient: new StubHttpClient()))->options()->listStrikes('account-1', 'AAPL', 'someday');
            $this->fail('the call should have been refused');
        } catch (InvalidArgumentException $e) {
            $this->assertStringStartsWith('expirationDate must ', $e->getMessage());
            $this->assertStringNotContainsString('Options.', $e->getMessage());
        }
    }

    #[DataProvider('statuses')]
    public function testAReadIsNeverOutcomeUnknown(int $status): void
    {
        $e = self::failure(static fn (Client $c) => $c->account()->get(), $status);

        $this->assertFalse($e->outcomeUnknown);
    }

    /** @return iterable<string, array{int}> */
    public static function statuses(): iterable
    {
        foreach ([400, 404, 408, 429, 500, 502, 503, 504] as $status) {
            yield (string) $status => [$status];
        }
    }

    public function testAPreviewSendsNoIdempotencyKey(): void
    {
        $preview = '{"dry_run":true,"result":null,"preview":{"would_change":[],"unchanged":[]}}';
        $http    = new StubHttpClient(new Response(200, [], $preview), new Response(200, [], '{"dry_run":true,"result":null,"preview":{}}'));
        $client  = new Client('token', httpClient: $http);

        $client->strategies()->previewEnable('strategy-1');

        $this->assertStringContainsString('dry_run=true', $http->requests[0]->getUri()->getQuery());
        $this->assertFalse($http->requests[0]->hasHeader('Idempotency-Key'), 'a preview changes nothing: it has no key');
    }

    public function testAPreviewRefusesAnIdempotencyKeyAndNothingIsSent(): void
    {
        $http   = new StubHttpClient();
        $client = new Client('token', httpClient: $http);

        $calls = [
            static fn () => $client->strategies()->previewEnable('strategy-1', options: new RequestOptions(idempotencyKey: 'my-key')),
            static fn () => $client->orders()->previewCreate('account-1', self::order(), new RequestOptions(idempotencyKey: 'my-key')),
        ];

        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('a preview takes no key');
            } catch (InvalidArgumentException $e) {
                $this->assertNotInstanceOf(ApiErrorException::class, $e);
                $this->assertInstanceOf(TradersPostException::class, $e);
            }
        }

        $this->assertSame([], $http->requests, 'nothing was sent');
    }

    public function testAReadRefusesAnIdempotencyKeyAndNothingIsSent(): void
    {
        $http   = new StubHttpClient();
        $client = new Client('token', httpClient: $http);

        $this->expectException(InvalidArgumentException::class);

        try {
            $client->account()->get(options: new RequestOptions(idempotencyKey: 'my-key'));
        } finally {
            $this->assertSame([], $http->requests, 'nothing was sent');
        }
    }

    #[DataProvider('protectedHeaders')]
    public function testAHeaderTheSdkOwnsIsRefusedInAnyCaseBeforeAnythingIsSent(string $name): void
    {
        $http   = new StubHttpClient();
        $client = new Client('token', httpClient: $http);

        try {
            $client->account()->get(options: new RequestOptions(headers: [$name => 'x']));
            $this->fail($name);
        } catch (InvalidArgumentException $e) {
            $this->assertInstanceOf(TradersPostException::class, $e);
            $this->assertSame([], $http->requests, 'nothing was sent');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function protectedHeaders(): iterable
    {
        foreach (['Authorization', 'authorization', 'AUTHORIZATION', 'Content-Type', 'content-type', 'Accept', 'ACCEPT', 'User-Agent', 'user-agent', 'Idempotency-Key', 'idempotency-key', 'Host', 'host'] as $name) {
            yield $name => [$name];
        }
    }

    public function testThePathOfTheBaseUrlIsAPrefixOfEveryRequestWithoutADoubleSlash(): void
    {
        foreach (['https://proxy.example/tp', 'https://proxy.example/tp/'] as $baseUrl) {
            $http   = new StubHttpClient(new Response(200, [], '{"id":"9a4c2e17-3d58-4b60-a1f9-7c0e5d8b3a26","name":"x","status":"paid","timezone":"UTC","is_active":true}'));
            $client = new Client('token', baseUrl: $baseUrl, httpClient: $http);

            $client->account()->get();

            $this->assertSame('/tp/v1/account', $http->requests[0]->getUri()->getPath(), $baseUrl);
        }
    }

    public function testThePathOfTheGatewayUrlIsAPrefixOfTheStreamPathWithoutADoubleSlash(): void
    {
        foreach (['wss://proxy.example/prefix', 'wss://proxy.example/prefix/', 'https://proxy.example/prefix/'] as $gateway) {
            $options = new StreamOptions(gatewayUrl: $gateway);

            $this->assertSame('wss://proxy.example/prefix/stream/market?x=1', $options->endpointUrl('wss://stream.traderspost.io/stream/market?x=1'), $gateway);
        }
    }

    /** The loop applies the same minimum to a goodbye of 0 ms and a `Retry-After` of 0 (`StreamTest`); this is the back-off itself. */
    public function testTheBackoffOfAReconnectIsAtLeastASecondEvenWithoutJitter(): void
    {
        foreach ([0, 1, 2, 5, 20] as $attempt) {
            $this->assertGreaterThanOrEqual(1.0, Backoff::delay($attempt, static fn (): float => 0.0), "attempt $attempt");
        }
    }
}
