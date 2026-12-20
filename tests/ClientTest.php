<?php

declare(strict_types=1);

namespace TradersPost\Tests;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use TradersPost\Client;
use TradersPost\ClientInterface;
use TradersPost\Exception\BadRequestException;
use TradersPost\Exception\ConfigurationException;
use TradersPost\Exception\ConflictException;
use TradersPost\Exception\MethodNotAllowedException;
use TradersPost\Exception\PayloadTooLargeException;
use TradersPost\Exception\UnsupportedMediaTypeException;
use TradersPost\Exception\ConnectionException;
use TradersPost\Exception\NotFoundException;
use TradersPost\Exception\RateLimitException;
use TradersPost\Exception\ServerException;
use TradersPost\Exception\TradersPostException;
use TradersPost\Exception\ValidationException;
use TradersPost\Model\AccountDetails;
use TradersPost\Model\CreateOrderInput;
use TradersPost\Model\DateRange;
use TradersPost\Model\OrderSide;
use TradersPost\Model\SignalStatusFilter;
use TradersPost\Model\OrderTypeValue;
use TradersPost\StrategiesResource;
use TradersPost\StrategiesResourceInterface;

/** The client against a test double of the network: no mock server needed. */
final class ClientTest extends TestCase
{
    private const ACCOUNT = '{"id":"9a4c2e17-3d58-4b60-a1f9-7c0e5d8b3a26","name":"Wage Capital","status":"paid","timezone":"America/New_York","is_active":true}';

    protected function tearDown(): void
    {
        putenv('TRADERSPOST_TOKEN');
        putenv('TRADERSPOST_BASE_URL');
    }

    public function testTheBaseUrlComesFromTheEnvironmentOrTheProductionDefault(): void
    {
        $http = new StubHttpClient(new Response(200, [], self::ACCOUNT), new Response(200, [], self::ACCOUNT), new Response(200, [], self::ACCOUNT));

        (new Client('token', httpClient: $http))->account()->get();
        putenv('TRADERSPOST_BASE_URL=https://dev.example.test/');
        (new Client('token', httpClient: $http))->account()->get();
        (new Client('token', 'https://explicit.test', httpClient: $http))->account()->get();

        $this->assertSame('https://api.traderspost.io/v1/account', (string) $http->requests[0]->getUri());
        $this->assertSame('https://dev.example.test/v1/account', (string) $http->requests[1]->getUri());
        $this->assertSame('https://explicit.test/v1/account', (string) $http->requests[2]->getUri());
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+/', Client::VERSION);
    }

    public function testEachBadOptionHasItsOwnMessage(): void
    {
        try {
            new Client('token', timeout: 0.0);
            $this->fail('refused');
        } catch (ConfigurationException $e) {
            $this->assertSame('timeout must be positive.', $e->getMessage());
        }
    }

    public function testTheSleeperReplacesTheBlockingWaitAndOnResponseSeesEveryAnswer(): void
    {
        $waits = [];
        $seen  = [];
        $http  = new StubHttpClient(new Response(429, ['Retry-After' => '3'], '{}'), new Response(200, ['Idempotent-Replayed' => 'true'], self::ACCOUNT));
        $client = new Client(
            'token',
            httpClient: $http,
            sleeper: static function (float $seconds) use (&$waits): void {
                $waits[] = $seconds;
            },
            onResponse: static function ($response, $request) use (&$seen): void {
                $seen[] = [$response->getStatusCode(), $response->getHeaderLine('Idempotent-Replayed'), $request->getMethod()];
            },
        );

        $client->account()->get();

        $this->assertSame([3.0], $waits);
        $this->assertSame([[429, '', 'GET'], [200, 'true', 'GET']], $seen);
    }

    public function testStatusesThatHadNoClassHaveOne(): void
    {
        foreach ([400 => BadRequestException::class, 405 => MethodNotAllowedException::class, 413 => PayloadTooLargeException::class, 415 => UnsupportedMediaTypeException::class] as $status => $class) {
            try {
                (new Client('token', httpClient: new StubHttpClient(new Response($status, [], '{"code":"x"}'))))->strategies()->get('id');
                $this->fail('refused');
            } catch (TradersPostException $e) {
                $this->assertInstanceOf($class, $e);
            }
        }
    }

    public function testIsRetryableFollowsThePolicyOfTheMethod(): void
    {
        $write = new Client('token', httpClient: new StubHttpClient(new Response(504, [], '{}')), maxRetries: 0);
        $read  = new Client('token', httpClient: new StubHttpClient(new Response(504, [], '{}')), maxRetries: 0);
        $kept  = new Client('token', httpClient: new StubHttpClient(new Response(409, ['Idempotency-Key-Kept' => 'true'], '{}')), maxRetries: 0);

        try {
            $write->strategies()->enable('s');
        } catch (TradersPostException $e) {
            $this->assertFalse($e->isRetryable(), 'a 504 may have applied a write');
        }

        try {
            $read->account()->get();
        } catch (TradersPostException $e) {
            $this->assertTrue($e->isRetryable());
        }

        try {
            $kept->strategies()->enable('s');
        } catch (ConflictException $e) {
            $this->assertTrue($e->isKeyKept());
            $this->assertFalse($e->isRetryable());
        }
    }

    public function testAnArgumentTheApiRefusesIsAValidationExceptionNotAnInvalidArgumentException(): void
    {
        $http = new StubHttpClient();

        try {
            (new Client('token', httpClient: $http))->strategies()->list(limit: 1000);
            $this->fail('refused');
        } catch (ValidationException $e) {
            $this->assertSame(0, $e->status);
            $this->assertSame('invalid_argument', $e->problemCode);
            $this->assertStringContainsString('limit', $e->getMessage());
            $this->assertSame([], $http->requests);
        }
    }

    public function testADateRangeTakesDateTimesAndFiltersTakeEnums(): void
    {
        $http   = new StubHttpClient(new Response(200, [], '{"data":[],"pagination":{"limit":25,"has_more":false,"next_cursor":null}}'));
        $client = new Client('token', httpClient: $http);

        $client->signals()->list(status: SignalStatusFilter::FAILED, dateRange: DateRange::CUSTOM, start: new \DateTimeImmutable('2026-01-31T09:30:00-05:00'), end: '2026-02-01T00:00:00Z');

        parse_str($http->requests[0]->getUri()->getQuery(), $query);
        $this->assertSame('2026-01-31T09:30:00-05:00', $query['start']);
        $this->assertSame('2026-02-01T00:00:00Z', $query['end']);
        $this->assertSame('custom', $query['date_range']);
        $this->assertSame('failed', $query['status']);
    }

    public function testAModelLeftIncompleteReadsAsNullAndIsSentWithoutTheMissingFields(): void
    {
        $order = new CreateOrderInput(symbol: 'AAPL');

        $this->assertNull($order->getSide());
        $this->assertSame('{"symbol":"AAPL"}', json_encode($order, JSON_THROW_ON_ERROR));
    }

    public function testListsTakeArraysAndAnOmittedBodyIsEmptyAndAnIdIsNamedForWhatItIs(): void
    {
        $http   = new StubHttpClient(new Response(200, [], '{"data":[],"pagination":{"limit":25,"has_more":false,"next_cursor":null}}'), new Response(200, [], '{"dry_run":false,"result":{"id":"x","enabled":true,"changed":true},"preview":null}'));
        $client = new Client('token', httpClient: $http);

        $client->positions()->list(connectionAccountId: 'acc-1', symbols: ['AAPL', 'MSFT']);
        try {
            $client->strategies()->update('s-1');
        } catch (TradersPostException) {
            // the answer is not an update: only the request matters
        }

        $this->assertSame('/v1/connection-accounts/acc-1/positions', $http->requests[0]->getUri()->getPath());
        $this->assertStringContainsString('symbols=AAPL%2CMSFT', $http->requests[0]->getUri()->getQuery());
        $this->assertSame('{}', (string) $http->requests[1]->getBody());
    }

    public function testAClientWithoutATokenIsRefusedAtConstruction(): void
    {
        putenv('TRADERSPOST_TOKEN');

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('TRADERSPOST_TOKEN');

        new Client();
    }

    public function testAnEmptyTokenIsRefusedToo(): void
    {
        $this->expectException(ConfigurationException::class);

        new Client('  ');
    }

    public function testTheTokenComesFromTheEnvironmentWhenOmitted(): void
    {
        putenv('TRADERSPOST_TOKEN=from-env');
        $http = new StubHttpClient(new Response(200, [], self::ACCOUNT));

        (new Client(httpClient: $http))->account()->get();

        $this->assertSame('Bearer from-env', $http->requests[0]->getHeaderLine('Authorization'));
    }

    public function testOptionsOutOfRangeAreRefused(): void
    {
        $this->expectException(ConfigurationException::class);

        new Client('token', maxRetries: -1);
    }

    public function testTheInjectedHttpClientSendsTheRequestWithTheUserAgentSuffix(): void
    {
        $http   = new StubHttpClient(new Response(200, [], self::ACCOUNT));
        $client = new Client('token', 'https://example.test/', httpClient: $http, userAgentSuffix: 'my-bot/2');

        $account = $client->account()->get();

        $this->assertSame('Wage Capital', $account->getName());
        $this->assertCount(1, $http->requests);
        $this->assertSame('https://example.test/v1/account', (string) $http->requests[0]->getUri());
        $this->assertMatchesRegularExpression('#^traderspost-php/\S+ my-bot/2$#', $http->requests[0]->getHeaderLine('User-Agent'));
    }

    public function testAWriteCarriesAnIdempotencyKeyThatTheCallerCanChoose(): void
    {
        $answer = '{"dry_run":false,"result":{"id":"8f0c2b6e-4a1d-4f7e-9c35-2d1e7a9b0c11","enabled":true,"changed":true},"preview":null}';
        $http   = new StubHttpClient(new Response(200, [], $answer), new Response(200, [], $answer));
        $client = new Client('token', httpClient: $http);

        $client->strategies()->enable('strat-1');
        $client->strategies()->enable('strat-1', idempotencyKey: 'mine');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $http->requests[0]->getHeaderLine('Idempotency-Key'));
        $this->assertSame('mine', $http->requests[1]->getHeaderLine('Idempotency-Key'));
    }

    public function testAnOrderIsSentWithItsQuantityAsAStringAndEveryRetryCarriesTheSameKeyAndBody(): void
    {
        $limited = new Response(429, ['Retry-After' => '0'], '{"status":429,"code":"rate_limited","title":"Too many"}');
        $http    = new StubHttpClient($limited, $limited, $limited);
        $client      = new Client('token', httpClient: $http);

        try {
            $client->orders()->create('account-1', new CreateOrderInput(symbol: 'AAPL', side: OrderSide::BUY, quantity: '10.5', orderType: OrderTypeValue::MARKET));
            $this->fail('the call should have failed');
        } catch (RateLimitException) {
            $this->assertCount(3, $http->requests, 'one call and two retries');
        }

        $key = $http->requests[0]->getHeaderLine('Idempotency-Key');
        $this->assertNotSame('', $key);

        foreach ($http->requests as $request) {
            $this->assertSame('POST', $request->getMethod());
            $this->assertSame($key, $request->getHeaderLine('Idempotency-Key'));
            $this->assertSame('10.5', json_decode((string) $request->getBody(), true)['quantity']);
        }
    }

    public function testAWriteIsNotRetriedAfterABare502Or504Or503WithoutRetryAfter(): void
    {
        foreach ([[502, []], [504, []], [503, []]] as [$status, $headers]) {
            $http   = new StubHttpClient(new Response($status, $headers, '{}'));
            $client = new Client('token', httpClient: $http);

            try {
                $client->strategies()->enable('strat-1');
                $this->fail('the call should have failed');
            } catch (ServerException) {
                $this->assertCount(1, $http->requests, (string) $status);
            }
        }
    }

    public function testAnOrderOrAPositionCloseIsRetriedOnlyAfterA429(): void
    {
        $order = new CreateOrderInput(symbol: 'AAPL', side: OrderSide::BUY, orderType: OrderTypeValue::MARKET, quantity: '1');
        $busy  = ['Retry-After' => '0'];

        $http = new StubHttpClient(new Response(503, $busy, '{}'));
        try {
            (new Client('token', httpClient: $http))->orders()->create('acc', $order);
            $this->fail('refused');
        } catch (ServerException $e) {
            $this->assertCount(1, $http->requests, 'a 503 with Retry-After is not retried for an order');
            $this->assertFalse($e->isRetryable());
        }

        $http = new StubHttpClient(new Response(503, $busy, '{}'));
        try {
            (new Client('token', httpClient: $http))->positions()->close('acc', 'AAPL');
            $this->fail('refused');
        } catch (ServerException) {
            $this->assertCount(1, $http->requests);
        }

        $http = new StubHttpClient(new Response(429, $busy, '{}'), new Response(503, $busy, '{}'));
        try {
            (new Client('token', httpClient: $http))->orders()->create('acc', $order);
            $this->fail('refused');
        } catch (ServerException) {
            $this->assertCount(2, $http->requests, 'a 429 is retried, then the 503 is not');
            $this->assertSame($http->requests[0]->getHeaderLine('Idempotency-Key'), $http->requests[1]->getHeaderLine('Idempotency-Key'));
        }

        $http = new StubHttpClient(new Response(503, $busy, '{}'), new Response(200, [], '{}'));
        try {
            (new Client('token', httpClient: $http))->strategies()->enable('s');
        } catch (TradersPostException) {
            // the second answer is not an enable: only the retry of an ordinary write matters
        }
        $this->assertCount(2, $http->requests, 'an ordinary write is retried after a 503 with Retry-After');
    }

    public function testAReadIsRetriedAfter502And504AndNoAnswer(): void
    {
        $http   = new StubHttpClient(new Response(502, [], '{}'), new Response(504, [], '{}'), new Response(200, [], self::ACCOUNT));
        $client = new Client('token', httpClient: $http);

        $this->assertSame('Wage Capital', $client->account()->get()->getName());
        $this->assertCount(3, $http->requests);
    }

    public function testAWriteIsNotRetriedAfterATimeoutButIsAfterARefusedConnection(): void
    {
        $request = new \GuzzleHttp\Psr7\Request('POST', '/');
        $timeout = new \GuzzleHttp\Exception\ConnectException('cURL error 28: Operation timed out after 30000 ms', $request, null, ['errno' => 28]);
        $refused = new \GuzzleHttp\Exception\ConnectException('cURL error 7: Failed to connect', $request, null, ['errno' => 7]);
        $answer  = '{"dry_run":false,"result":{"id":"8f0c2b6e-4a1d-4f7e-9c35-2d1e7a9b0c11","enabled":true,"changed":true},"preview":null}';

        $http = new StubHttpClient($timeout);

        try {
            (new Client('token', httpClient: $http))->strategies()->enable('strat-1');
            $this->fail('the call should have failed');
        } catch (ConnectionException) {
            $this->assertCount(1, $http->requests);
        }

        $http = new StubHttpClient($refused, new Response(200, [], $answer));
        (new Client('token', httpClient: $http))->strategies()->enable('strat-1');
        $this->assertCount(2, $http->requests);
        $this->assertSame($http->requests[0]->getHeaderLine('Idempotency-Key'), $http->requests[1]->getHeaderLine('Idempotency-Key'));
    }

    public function testAFailureWithAnUnknownOutcomeIsNeverRetried(): void
    {
        $http   = new StubHttpClient(new Response(503, ['Retry-After' => '0'], '{"status":503,"code":"outcome_unknown","title":"Unknown","outcome_unknown":true}'));
        $client = new Client('token', httpClient: $http);

        try {
            $client->strategies()->enable('strat-1');
            $this->fail('the call should have failed');
        } catch (ServerException $e) {
            $this->assertCount(1, $http->requests);
            $this->assertSame('outcome_unknown', $e->problemCode);
        }
    }

    public function testAKeptKeyIsNeverRetried(): void
    {
        $http   = new StubHttpClient(new Response(502, ['Idempotency-Key-Kept' => 'true'], '{}'));
        $client = new Client('token', httpClient: $http);

        $this->expectException(ServerException::class);

        try {
            $client->strategies()->enable('strat-1');
        } finally {
            $this->assertCount(1, $http->requests);
        }
    }

    public function testNoAnswerToAReadIsRetriedAndThenReportedAsAConnectionException(): void
    {
        $down   = new class ('refused') extends \RuntimeException implements NetworkExceptionInterface {
            public function getRequest(): RequestInterface
            {
                return new \GuzzleHttp\Psr7\Request('GET', '/');
            }
        };
        $http   = new StubHttpClient($down, $down, $down);
        $client = new Client('token', httpClient: $http);

        try {
            $client->account()->get();
            $this->fail('the call should have failed');
        } catch (ConnectionException $e) {
            $this->assertCount(3, $http->requests);
            $this->assertSame(0, $e->status);
            $this->assertTrue($e->isRetryable());
            $this->assertSame($down, $e->getPrevious());
        }
    }

    public function testMaxRetriesZeroSendsOnce(): void
    {
        $http   = new StubHttpClient(new Response(429, ['Retry-After' => '7'], '{"status":429,"code":"rate_limited","title":"Too many","detail":"Slow down."}'));
        $client = new Client('token', httpClient: $http, maxRetries: 0);

        try {
            $client->account()->get();
            $this->fail('the call should have failed');
        } catch (RateLimitException $e) {
            $this->assertCount(1, $http->requests);
            $this->assertSame(7, $e->retryAfter);
            $this->assertSame('rate_limited', $e->problemCode);
            $this->assertSame('Slow down.', $e->getMessage());
            $this->assertTrue($e->isRetryable());
        }
    }

    public function testAProblemBecomesATypedExceptionWithoutTheBodyInItsMessage(): void
    {
        $problem = '{"type":"about:blank","title":"Unprocessable Content","status":422,"code":"validation_failed","detail":"Quantity is not a decimal.","request_id":"req-9","errors":[{"field":"quantity","message":"Must be a string."}]}';
        $http    = new StubHttpClient(new Response(422, ['X-Request-Id' => 'header-id', 'Content-Type' => 'application/problem+json'], $problem));
        $client  = new Client('token', httpClient: $http);

        try {
            $client->orders()->create('account-1', new CreateOrderInput(symbol: 'AAPL', side: OrderSide::BUY, quantity: '1', orderType: OrderTypeValue::MARKET));
            $this->fail('the call should have failed');
        } catch (ValidationException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame(422, $e->getCode());
            $this->assertSame('validation_failed', $e->problemCode);
            $this->assertSame('Quantity is not a decimal.', $e->getMessage());
            $this->assertSame('req-9', $e->requestId);
            $this->assertNull($e->retryAfter);
            $this->assertFalse($e->isRetryable());
            $this->assertSame('quantity', $e->errors()[0]->getField());
            $this->assertSame('Must be a string.', $e->errors()[0]->getMessage());
            $this->assertSame('validation_failed', $e->problem->getCode());
            $this->assertSame(['header-id'], $e->headers['X-Request-Id']);
            $this->assertInstanceOf(TradersPostException::class, $e);
        }
    }

    public function testTheRequestIdFallsBackToTheHeaderAndTheMessageToTheStatus(): void
    {
        $http   = new StubHttpClient(new Response(404, ['X-Request-Id' => 'header-id'], 'not json'));
        $client = new Client('token', httpClient: $http);

        try {
            $client->strategies()->get('missing');
            $this->fail('the call should have failed');
        } catch (NotFoundException $e) {
            $this->assertSame('header-id', $e->requestId);
            $this->assertSame('HTTP 404', $e->getMessage());
            $this->assertNull($e->problem);
            $this->assertNull($e->problemCode);
        }
    }

    public function testTheClientAndItsResourcesCanBeMocked(): void
    {
        $strategies = $this->createMock(StrategiesResourceInterface::class);
        $strategies->method('get')->willThrowException(new NotFoundException('There is no such strategy.', 404, 'not_found'));
        $client = $this->createMock(ClientInterface::class);
        $client->method('strategies')->willReturn($strategies);

        $this->expectException(NotFoundException::class);

        $client->strategies()->get('missing');
    }

    public function testTheClassesAreNotFinalSoTheyCanBeMockedToo(): void
    {
        $account = new AccountDetails(name: 'Mocked');
        $client  = $this->createMock(Client::class);
        $client->method('strategies')->willReturn($this->createMock(StrategiesResource::class));

        $this->assertInstanceOf(StrategiesResourceInterface::class, $client->strategies());
        $this->assertSame('Mocked', $account->getName());
    }
}
