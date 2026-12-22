<?php

declare(strict_types=1);

namespace TradersPost\Tests;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use TradersPost\Client;
use TradersPost\RequestOptions;
use TradersPost\ClientInterface;
use TradersPost\Exception\ApiErrorException;
use TradersPost\Exception\AuthenticationException;
use TradersPost\Exception\BadRequestException;
use TradersPost\Exception\InvalidArgumentException;
use TradersPost\Exception\PaymentRequiredException;
use TradersPost\Exception\PermissionException;
use TradersPost\Exception\TimeoutException;
use TradersPost\Exception\ConfigurationException;
use TradersPost\Exception\ConflictException;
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
use TradersPost\Model\OrderType;
use TradersPost\Resource\StrategiesResource;
use TradersPost\Resource\StrategiesResourceInterface;
use TypeError;

/** The client against a test double of the network: no mock server needed. */
final class ClientTest extends TestCase
{
    private const ACCOUNT = '{"id":"9a4c2e17-3d58-4b60-a1f9-7c0e5d8b3a26","name":"Wage Capital","status":"paid","timezone":"America/New_York","is_active":true}';

    protected function tearDown(): void
    {
        putenv('TRADERSPOST_TOKEN');
        putenv('TRADERSPOST_BASE_URL');
        putenv('TRADERSPOST_GATEWAY_URL');
    }

    public function testTheBaseUrlIsTheProductionDefaultOrTheExplicitOptionAndNeverTheEnvironment(): void
    {
        $http = new StubHttpClient(new Response(200, [], self::ACCOUNT), new Response(200, [], self::ACCOUNT), new Response(200, [], self::ACCOUNT));

        (new Client('token', httpClient: $http))->account()->get();
        putenv('TRADERSPOST_BASE_URL=https://dev.example.test/'); // a stray variable must not move the token to another host
        (new Client('token', httpClient: $http))->account()->get();
        (new Client('token', 'https://explicit.test', httpClient: $http))->account()->get();

        $this->assertSame('https://api.traderspost.io/v1/account', (string) $http->requests[0]->getUri());
        $this->assertSame('https://api.traderspost.io/v1/account', (string) $http->requests[1]->getUri());
        $this->assertSame('https://explicit.test/v1/account', (string) $http->requests[2]->getUri());
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+/', Client::VERSION);
    }

    public function testFromEnvReadsTheThreeVariablesOnlyWhenCalledAndAnArgumentWins(): void
    {
        putenv('TRADERSPOST_TOKEN=env-token');
        putenv('TRADERSPOST_BASE_URL=https://dev.example.test/');
        putenv('TRADERSPOST_GATEWAY_URL=wss://gw.dev.example.test');
        $http = new StubHttpClient(new Response(200, [], self::ACCOUNT), new Response(200, [], self::ACCOUNT), new Response(200, [], self::ACCOUNT), new Response(200, [], self::ACCOUNT));

        (new Client(httpClient: $http))->account()->get();
        $this->assertSame('https://api.traderspost.io/v1/account', (string) $http->requests[0]->getUri(), 'the plain constructor still ignores the URL variables');
        $this->assertNull((new Client(httpClient: $http))->streamingSession()->gatewayUrl);

        $fromEnv = Client::fromEnv(httpClient: $http);
        $fromEnv->account()->get();
        $this->assertSame('https://dev.example.test/v1/account', (string) $http->requests[1]->getUri());
        $this->assertSame('Bearer env-token', $http->requests[1]->getHeaderLine('Authorization'));
        $this->assertSame('wss://gw.dev.example.test', $fromEnv->streamingSession()->gatewayUrl);

        $explicit = Client::fromEnv('arg-token', 'https://arg.test', httpClient: $http, gatewayUrl: 'wss://arg-gw.test');
        $explicit->account()->get();
        $this->assertSame('https://arg.test/v1/account', (string) $http->requests[2]->getUri());
        $this->assertSame('Bearer arg-token', $http->requests[2]->getHeaderLine('Authorization'));
        $this->assertSame('wss://arg-gw.test', $explicit->streamingSession()->gatewayUrl);

        putenv('TRADERSPOST_BASE_URL=');
        putenv('TRADERSPOST_GATEWAY_URL=  ');
        $empty = Client::fromEnv(httpClient: $http);
        $empty->account()->get();
        $this->assertSame('https://api.traderspost.io/v1/account', (string) $http->requests[3]->getUri(), 'an empty variable counts as unset');
        $this->assertNull($empty->streamingSession()->gatewayUrl);
    }

    public function testFromEnvWithoutATokenIsAConfigurationException(): void
    {
        putenv('TRADERSPOST_TOKEN');
        $this->expectException(ConfigurationException::class);

        Client::fromEnv();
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

    public function testOnResponseSeesEveryAnswerAndTheClientNeverSendsACallTwice(): void
    {
        $seen   = [];
        $http   = new StubHttpClient(new Response(429, ['Retry-After' => '3'], '{}'), new Response(200, ['Idempotent-Replayed' => 'true'], self::ACCOUNT));
        $client = new Client(
            'token',
            httpClient: $http,
            onResponse: static function ($response, $request) use (&$seen): void {
                $seen[] = [$response->getStatusCode(), $response->getHeaderLine('Idempotent-Replayed'), $request->getMethod()];
            },
        );

        try {
            $client->account()->get();
            $this->fail('the 429 is raised, not retried');
        } catch (RateLimitException) {
            $this->assertCount(1, $http->requests, 'the SDK never retries');
        }

        $client->account()->get();

        $this->assertSame([[429, '', 'GET'], [200, 'true', 'GET']], $seen);
    }

    public function testRetryAfterIsSecondsFromDeltaSecondsOrAnHttpDateAndNullWhenAbsent(): void
    {
        $date   = gmdate('D, d M Y H:i:s \G\M\T', time() + 90);
        $cases  = [['120', 120.0], [$date, 90.0], ['', null], ['soon', null]];

        foreach ($cases as [$header, $expected]) {
            $headers = $header === '' ? [] : ['Retry-After' => $header];
            $client  = new Client('token', httpClient: new StubHttpClient(new Response(429, $headers, '{}')));

            try {
                $client->account()->get();
                $this->fail('refused');
            } catch (RateLimitException $e) {
                if ($expected === null) {
                    $this->assertNull($e->retryAfter, $header);
                } else {
                    $this->assertEqualsWithDelta($expected, $e->retryAfter, 2.0, $header);
                    $this->assertIsFloat($e->retryAfter);
                }
            }
        }
    }

    public function testAnExceptionCarriesEverythingACallerNeedsToDecide(): void
    {
        $body = '{"status":503,"code":"unavailable","title":"Busy","request_id":"req-7"}';
        $http = new StubHttpClient(new Response(503, ['Retry-After' => '5', 'X-Request-Id' => 'h-7', 'X-Other' => 'x'], $body));

        try {
            (new Client('token', httpClient: $http))->strategies()->enable('s', idempotencyKey: 'my-key');
            $this->fail('refused');
        } catch (ServerException $e) {
            $this->assertSame(503, $e->status);
            $this->assertSame($body, $e->body);
            $this->assertSame(5.0, $e->retryAfter);
            $this->assertSame('req-7', $e->requestId);
            $this->assertSame('my-key', $e->idempotencyKey);
            $this->assertSame(['x'], $e->headers['X-Other']);
            $this->assertSame(['5'], $e->headers['Retry-After']);
            $this->assertSame('unavailable', $e->problem->getCode());
        }

        $read = new StubHttpClient(new Response(500, [], '{}'));

        try {
            (new Client('token', httpClient: $read))->account()->get();
            $this->fail('refused');
        } catch (ServerException $e) {
            $this->assertNull($e->idempotencyKey, 'a read has no key');
        }

        $write = new StubHttpClient(new Response(500, [], '{}'));

        try {
            (new Client('token', httpClient: $write))->strategies()->enable('s');
            $this->fail('refused');
        } catch (ServerException $e) {
            $this->assertSame($write->requests[0]->getHeaderLine('Idempotency-Key'), $e->idempotencyKey, 'the generated key is on the exception');
        }
    }

    public function testACallerCanRepeatAWriteWithTheKeyOfTheFailure(): void
    {
        $answer = '{"dry_run":false,"result":{"id":"8f0c2b6e-4a1d-4f7e-9c35-2d1e7a9b0c11","enabled":true,"changed":true},"preview":null}';
        $http   = new StubHttpClient(new Response(429, ['Retry-After' => '0'], '{}'), new Response(200, [], $answer));
        $client = new Client('token', httpClient: $http);

        try {
            $client->strategies()->enable('strat-1');
            $this->fail('refused');
        } catch (RateLimitException $e) {
            $client->strategies()->enable('strat-1', idempotencyKey: (string) $e->idempotencyKey);
        }

        $this->assertCount(2, $http->requests);
        $this->assertSame($http->requests[0]->getHeaderLine('Idempotency-Key'), $http->requests[1]->getHeaderLine('Idempotency-Key'));
    }

    public function testListAllFetchesOnePageAtATimeOnlyWhenTheLoopAsksForIt(): void
    {
        $page1 = '{"data":[{"id":"a","name":"A"},{"id":"b","name":"B"}],"pagination":{"next_cursor":"c2","has_more":true}}';
        $page2 = '{"data":[{"id":"c","name":"C"}],"pagination":{"next_cursor":null,"has_more":false}}';
        $http  = new StubHttpClient(new Response(200, [], $page1), new Response(200, [], $page2));

        $items = (new Client('token', httpClient: $http))->brokers()->listAll(limit: 2);
        $this->assertCount(0, $http->requests, 'nothing is requested until the loop starts');

        foreach ($items as $_) {
            break;
        }
        $this->assertCount(1, $http->requests, 'the first item needs the first page only');

        $items->next();
        $this->assertCount(1, $http->requests, 'the second item of the page is already there: no request');

        $items->next();
        $this->assertCount(2, $http->requests, 'the next page is fetched when the loop reaches it, and no item costs a request of its own');
        $this->assertSame('c2', $http->requests[1]->getUri()->getQuery() === '' ? '' : (string) (function () use ($http) {
            parse_str($http->requests[1]->getUri()->getQuery(), $q);

            return $q['cursor'] ?? '';
        })());
    }

    public function testAShortTimeoutOfACallTimesOutWhileTheClientsDefaultWouldNot(): void
    {
        // a Guzzle handler that is slower than half a second: it times out when the request's `timeout` is shorter than that
        $seen    = [];
        $handler = static function (RequestInterface $request, array $options) use (&$seen) {
            $seen[] = $options['timeout'] ?? null;

            return ($options['timeout'] ?? 0) < 1.0
                ? \GuzzleHttp\Promise\Create::rejectionFor(new \GuzzleHttp\Exception\ConnectException('cURL error 28: Operation timed out after 500 ms', $request, null, ['errno' => 28]))
                : \GuzzleHttp\Promise\Create::promiseFor(new Response(200, [], self::ACCOUNT));
        };
        $client = new Client('token', httpClient: new \GuzzleHttp\Client(['handler' => $handler, 'timeout' => 30.0]));

        $this->assertSame('Wage Capital', $client->account()->get()->getName(), 'the default timeout is long enough');

        try {
            $client->account()->get(options: new RequestOptions(timeout: 0.5));
            $this->fail('the call should have timed out');
        } catch (TimeoutException $e) {
            $this->assertSame([30.0, 0.5], $seen);
            $this->assertNotNull($e->getPrevious());
        }
    }

    public function testExtraHeadersOfACallAreSentAndNeverReplaceTheOnesTheSdkOwns(): void
    {
        $http = new StubHttpClient(new Response(200, [], self::ACCOUNT), new Response(200, [], self::ACCOUNT));
        $client = new Client('token', httpClient: $http);

        $client->account()->get(options: new RequestOptions(headers: ['X-Trace-Id' => 'abc-123']));
        $client->account()->get();

        $this->assertSame('abc-123', $http->requests[0]->getHeaderLine('X-Trace-Id'));
        $this->assertSame('Bearer token', $http->requests[0]->getHeaderLine('Authorization'));
        $this->assertFalse($http->requests[1]->hasHeader('X-Trace-Id'), 'the options of one call do not stay on the next');

        foreach (['Authorization', 'content-type', 'Accept', 'User-Agent', 'Idempotency-Key'] as $name) {
            try {
                new RequestOptions(headers: [$name => 'x']);
                $this->fail($name);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheIdempotencyKeyOfAWriteCanBeSetByTheOptionsAndIsRefusedOnARead(): void
    {
        $answer = '{"dry_run":false,"result":{"id":"8f0c2b6e-4a1d-4f7e-9c35-2d1e7a9b0c11","enabled":true,"changed":true},"preview":null}';
        $http   = new StubHttpClient(new Response(200, [], $answer), new Response(200, [], self::ACCOUNT));
        $client = new Client('token', httpClient: $http);

        $client->strategies()->enable('s', options: new RequestOptions(idempotencyKey: 'from-options'));
        $this->assertSame('from-options', $http->requests[0]->getHeaderLine('Idempotency-Key'));

        try {
            $client->account()->get(options: new RequestOptions(idempotencyKey: 'nope'));
            $this->fail('a read has no key');
        } catch (InvalidArgumentException) {
            $this->assertCount(1, $http->requests, 'nothing was sent');
        }
    }

    public function testTheOnResponseOfACallSeesTheFinalAnswerAfterTheClients(): void
    {
        $order = [];
        $http  = new StubHttpClient(new Response(200, ['X-Request-Id' => 'r-1'], self::ACCOUNT), new Response(429, ['X-Request-Id' => 'r-2'], '{}'));
        $client = new Client('token', httpClient: $http, onResponse: static function () use (&$order): void {
            $order[] = 'client';
        });
        $seen = [];
        $options = new RequestOptions(onResponse: static function ($response, $request) use (&$order, &$seen): void {
            $order[] = 'call';
            $seen[]  = [$response->getStatusCode(), $response->getHeaderLine('X-Request-Id'), $request->getMethod()];
        });

        $client->account()->get(options: $options);

        try {
            $client->account()->get(options: $options);
        } catch (RateLimitException) {
            // the callback saw the failure too
        }

        $this->assertSame([[200, 'r-1', 'GET'], [429, 'r-2', 'GET']], $seen);
        $this->assertSame(['client', 'call', 'client', 'call'], $order);
    }

    public function testTheOptionsReachEveryPageOfAListAll(): void
    {
        $page1 = '{"data":[{"id":"a","name":"A"}],"pagination":{"next_cursor":"c2","has_more":true}}';
        $page2 = '{"data":[{"id":"c","name":"C"}],"pagination":{"next_cursor":null,"has_more":false}}';
        $http  = new StubHttpClient(new Response(200, [], $page1), new Response(200, [], $page2));

        foreach ((new Client('token', httpClient: $http))->brokers()->listAll(options: new RequestOptions(headers: ['X-Trace-Id' => 't'])) as $_) {
        }

        $this->assertCount(2, $http->requests);
        $this->assertSame('t', $http->requests[0]->getHeaderLine('X-Trace-Id'));
        $this->assertSame('t', $http->requests[1]->getHeaderLine('X-Trace-Id'));
    }

    public function testARequestOptionsRefusesATimeoutThatIsNotPositive(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RequestOptions(timeout: 0.0);
    }

    public function testAnEnumValueTheSdkDoesNotKnowKeepsItsRawValueAndGoesBackUnchanged(): void
    {
        $http  = new StubHttpClient(
            new Response(200, [], '{"id":"s1","name":"Momentum","asset_class":"hyperspace"}'),
            new Response(200, [], '{"id":"s2","name":"Known","asset_class":"crypto"}'),
        );
        $client = new Client('token', httpClient: $http);

        $strategy = $client->strategies()->get('s1');

        $this->assertSame(\TradersPost\Model\AssetClass::UNRECOGNIZED, $strategy->getAssetClass(), 'the call did not fail');
        $this->assertTrue($strategy->hasUnknownValue('asset_class'));
        $this->assertSame('hyperspace', $strategy->rawValue('asset_class'), 'the raw value is kept');
        $sent = json_decode((string) json_encode(\TradersPost\ObjectSerializer::sanitizeForSerialization($strategy)), true);
        $this->assertSame('hyperspace', $sent['asset_class'], 'and it round-trips unchanged');

        $strategy->setAssetClass(\TradersPost\Model\AssetClass::CRYPTO);
        $this->assertFalse($strategy->hasUnknownValue('asset_class'), 'a value you set replaces it');
        $sent = json_decode((string) json_encode(\TradersPost\ObjectSerializer::sanitizeForSerialization($strategy)), true);
        $this->assertSame('crypto', $sent['asset_class']);

        $known = $client->strategies()->get('s2');
        $this->assertFalse($known->hasUnknownValue('asset_class'));
        $this->assertSame('crypto', $known->rawValue('asset_class'));
    }

    public function testDecimalsAreStringsAndANumberIsNotAccepted(): void
    {
        $input = new CreateOrderInput(symbol: 'AAPL', side: OrderSide::BUY, orderType: OrderType::MARKET, quantity: '0.30000000000000004');
        $this->assertSame('0.30000000000000004', $input->getQuantity(), 'a decimal stays the exact string');

        try {
            new CreateOrderInput(symbol: 'AAPL', side: OrderSide::BUY, orderType: OrderType::MARKET, quantity: 0.1 + 0.2);
            $this->fail('a float is not a decimal');
        } catch (\TypeError) {
            $this->addToAssertionCount(1);
        }

        foreach (['1e3', '0.1e-2', '1,5', '--1', ''] as $notPlain) {
            try {
                $input->setQuantity($notPlain);
                $this->fail($notPlain);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheGeneratedWrapperTypesAreMarkedInternalAndNoPublicMethodReturnsThem(): void
    {
        $wrappers = 0;

        foreach (glob(__DIR__ . '/../generated/src/Model/*.php') ?: [] as $file) {
            $name = basename($file, '.php');

            if (preg_match('/(Written|Previewed|Outcome)$/', $name) !== 1) {
                continue;
            }

            ++$wrappers;
            $doc = (new \ReflectionClass('TradersPost\\Model\\' . $name))->getDocComment();
            $this->assertIsString($doc, $name);
            $this->assertStringContainsString('@internal', $doc, $name);
        }

        $this->assertGreaterThan(100, $wrappers);

        foreach (glob(__DIR__ . '/../src/Resource/*Interface.php') ?: [] as $file) {
            $this->assertDoesNotMatchRegularExpression('/\): [^\n]*(Written|Previewed|Outcome)\b/', (string) file_get_contents($file), basename($file));
        }
    }

    public function testEachStatusIsItsOwnExceptionAndAnyOtherIsAnApiErrorNeverLost(): void
    {
        $map = [
            400 => BadRequestException::class, 401 => AuthenticationException::class, 402 => PaymentRequiredException::class, 403 => PermissionException::class,
            404 => NotFoundException::class, 409 => ConflictException::class, 422 => ValidationException::class, 429 => RateLimitException::class, 500 => ServerException::class,
            405 => ApiErrorException::class, 410 => ApiErrorException::class, 413 => ApiErrorException::class, 415 => ApiErrorException::class,
        ];

        foreach ($map as $status => $class) {
            try {
                (new Client('token', httpClient: new StubHttpClient(new Response($status, [], '{"code":"x"}'))))->strategies()->get('id');
                $this->fail('refused');
            } catch (ApiErrorException $e) {
                $this->assertSame($class, $e::class, (string) $status);
                $this->assertSame($status, $e->status);
            }
        }

        $this->assertNotInstanceOf(BadRequestException::class, new ValidationException('x', 422), '422 is a sibling of 400, not a kind of it');
        $this->assertInstanceOf(ApiErrorException::class, new ValidationException('x', 422));
        $this->assertInstanceOf(ApiErrorException::class, new BadRequestException('x', 400));
    }

    /** @return iterable<string, array{string, int, array<string, string>, string, bool, bool}> method, status, headers, body, retryable, outcomeUnknown */
    public static function outcomes(): iterable
    {
        $unknown = '{"outcome_unknown":true}';

        yield 'read 502' => ['GET', 502, [], '{}', true, false];
        yield 'read 503' => ['GET', 503, [], '{}', true, false];
        yield 'read 504' => ['GET', 504, [], '{}', true, false];
        yield 'read 500' => ['GET', 500, [], '{}', false, false];
        yield 'read 408' => ['GET', 408, [], '{}', false, false];
        yield 'write 429' => ['POST', 429, ['Retry-After' => '1'], '{}', true, false];
        yield 'write 503 with Retry-After' => ['POST', 503, ['Retry-After' => '1'], '{}', true, false];
        yield 'write 503 without Retry-After' => ['POST', 503, [], '{}', false, true];
        yield 'write 503 saying outcome_unknown' => ['POST', 503, ['Retry-After' => '1'], $unknown, false, true];
        yield 'write 503 with the key kept' => ['POST', 503, ['Retry-After' => '1', 'Idempotency-Key-Kept' => 'true'], '{}', false, true];
        yield 'write 502' => ['POST', 502, [], '{}', false, true];
        yield 'write 504' => ['DELETE', 504, [], '{}', false, true];
        yield 'write 408' => ['PUT', 408, [], '{}', false, true];
        yield 'write 500' => ['POST', 500, [], '{}', false, false];
        yield 'write 500 saying outcome_unknown' => ['POST', 500, [], $unknown, false, true];
        yield 'read 503 saying outcome_unknown' => ['GET', 503, [], $unknown, true, false];
        yield 'write 400' => ['POST', 400, [], '{}', false, false];
        yield 'write 409' => ['POST', 409, ['Idempotency-Key-Kept' => 'true'], '{}', false, false];
        yield 'write 422' => ['PATCH', 422, [], '{}', false, false];
    }

    /** @param array<string, string> $headers */
    #[\PHPUnit\Framework\Attributes\DataProvider('outcomes')]
    public function testRetryableAndOutcomeUnknownFollowTheMatrixAndAreNeverBothTrue(string $method, int $status, array $headers, string $body, bool $retryable, bool $unknown): void
    {
        $e = ApiErrorException::fromResponse(new Response($status, $headers, $body), $method);

        $this->assertSame($retryable, $e->isRetryable(), 'retryable');
        $this->assertSame($unknown, $e->outcomeUnknown, 'outcomeUnknown');
        $this->assertFalse($e->isRetryable() && $e->outcomeUnknown);
    }

    /** @return iterable<string, array{string, string, bool}> method, path, whether the call is an order or position write at the broker */
    public static function brokerPaths(): iterable
    {
        $account = '/v1/connection-accounts/0b0e7a6e-2e0e-4f0e-8d1b-0a4b8f5f3a11';

        yield 'order create' => ['POST', $account . '/orders', true];
        yield 'order modify' => ['PATCH', $account . '/orders/ord-1', true];
        yield 'order cancel' => ['DELETE', $account . '/orders/ord-1', true];
        yield 'cancel all orders' => ['DELETE', $account . '/orders', true];
        yield 'position close' => ['DELETE', $account . '/positions/AAPL', true];
        yield 'close all positions' => ['DELETE', $account . '/positions', true];
        yield 'order legs' => ['DELETE', $account . '/orders/ord-1/legs', false];
        yield 'order legs create' => ['POST', $account . '/orders/ord-1/legs', false];
        yield 'order read' => ['GET', $account . '/orders/ord-1', false];
        yield 'orders list' => ['GET', $account . '/orders', false];
        yield 'positions list' => ['GET', $account . '/positions', false];
        yield 'another write' => ['POST', '/v1/strategies/0b0e7a6e/enable', false];
    }

    /** One set of calls is an order or position write in every SDK; the rest keeps the rule of the other writes (500 is not unknown, 503 with Retry-After is repeatable). */
    #[\PHPUnit\Framework\Attributes\DataProvider('brokerPaths')]
    public function testOnlyTheSixOrderAndPositionWritesAreBrokerWrites(string $method, string $path, bool $broker): void
    {
        foreach ([[500, []], [502, []], [503, []], [504, []], [408, []], [503, ['Retry-After' => '1']]] as [$status, $headers]) {
            $http = new StubHttpClient(new Response($status, $headers, '{}'));

            try {
                (new \TradersPost\Internal\Transport($http))->send(new \GuzzleHttp\Psr7\Request($method, 'https://api.traderspost.io' . $path));
                $this->fail('refused');
            } catch (ApiErrorException $e) {
                $label = "$method $path $status";

                if ($broker) {
                    $this->assertTrue($e->outcomeUnknown, $label);
                    $this->assertFalse($e->isRetryable(), $label);
                } elseif ($method === 'GET') {
                    $this->assertFalse($e->outcomeUnknown, $label);
                } elseif ($status === 500) {
                    $this->assertFalse($e->outcomeUnknown, $label);
                } elseif ($status === 503 && $headers !== []) {
                    $this->assertTrue($e->isRetryable(), $label);
                }
            }
        }
    }

    /** @return iterable<string, array{int, array<string, string>, bool}> status, headers, whether the call is an order or position write */
    public static function brokerWrites(): iterable
    {
        foreach ([500 => [], 502 => [], 503 => [], 504 => [], 408 => []] as $status => $headers) {
            yield "broker write $status" => [$status, $headers, true];
        }

        yield 'broker write 503 with Retry-After' => [503, ['Retry-After' => '1'], true];
        yield 'broker write 503 with Retry-After and the key kept' => [503, ['Retry-After' => '1', 'Idempotency-Key-Kept' => 'true'], true];
    }

    /** @param array<string, string> $headers */
    #[\PHPUnit\Framework\Attributes\DataProvider('brokerWrites')]
    public function testForAnOrderOrPositionWriteEvery5xxAnd408IsOutcomeUnknownAndNeverRetryable(int $status, array $headers, bool $broker): void
    {
        $e = ApiErrorException::fromResponse(new Response($status, $headers, '{}'), 'POST', brokerWrite: $broker);

        $this->assertTrue($e->outcomeUnknown);
        $this->assertFalse($e->isRetryable());
    }

    public function testTheSameAnswersToAWriteThatIsNotAnOrderKeepTheOrdinaryRule(): void
    {
        $this->assertFalse(ApiErrorException::fromResponse(new Response(500, [], '{}'), 'POST')->outcomeUnknown);
        $this->assertFalse(ApiErrorException::fromResponse(new Response(503, ['Retry-After' => '1'], '{}'), 'POST')->outcomeUnknown);
        $this->assertTrue(ApiErrorException::fromResponse(new Response(503, ['Retry-After' => '1'], '{}'), 'POST')->isRetryable());
        $this->assertTrue(ApiErrorException::fromResponse(new Response(429, [], '{}'), 'POST', brokerWrite: true)->isRetryable(), 'a 429 applied nothing');
        $this->assertFalse(ApiErrorException::fromResponse(new Response(400, [], '{}'), 'POST', brokerWrite: true)->outcomeUnknown);
    }

    public function testNoAnswerAndATimeoutAreKnownOnlyBeforeTheRequestWasSent(): void
    {
        $request = new \GuzzleHttp\Psr7\Request('POST', '/');
        $cases   = [
            ['POST', new \GuzzleHttp\Exception\ConnectException('cURL error 28: Operation timed out after 30000 ms', $request, null, ['errno' => 28]), TimeoutException::class, false, true],
            ['POST', new \GuzzleHttp\Exception\ConnectException('cURL error 28: Connection timed out after 10000 ms', $request, null, ['errno' => 28]), TimeoutException::class, true, false],
            ['POST', new \GuzzleHttp\Exception\ConnectException('cURL error 7: Failed to connect', $request, null, ['errno' => 7]), ConnectionException::class, true, false],
            ['POST', new \GuzzleHttp\Exception\ConnectException('cURL error 56: Recv failure: Connection reset', $request, null, ['errno' => 56]), ConnectionException::class, false, true],
            ['GET', new \GuzzleHttp\Exception\ConnectException('cURL error 28: Operation timed out after 30000 ms', $request, null, ['errno' => 28]), TimeoutException::class, true, false],
            ['GET', new \GuzzleHttp\Exception\ConnectException('cURL error 56: Recv failure', $request, null, ['errno' => 56]), ConnectionException::class, true, false],
        ];

        foreach ($cases as [$method, $failure, $class, $retryable, $unknown]) {
            $client = new Client('token', httpClient: new StubHttpClient($failure));

            try {
                $method === 'GET' ? $client->account()->get() : $client->strategies()->enable('s');
                $this->fail('refused');
            } catch (TradersPostException $e) {
                $this->assertSame($class, $e::class, $failure->getMessage());
                $this->assertSame($retryable, $e->isRetryable(), $failure->getMessage() . ' retryable');
                $this->assertSame($unknown, $e->outcomeUnknown, $failure->getMessage() . ' unknown');
                $this->assertSame($failure, $e->getPrevious());
                $this->assertNotInstanceOf(ApiErrorException::class, $e);
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function unreadableAnswers(): iterable
    {
        yield 'HTML' => ['<html>Bad gateway</html>'];
        yield 'truncated JSON' => ['{"dry_run":false,"result":{'];
        yield 'an empty body' => [''];
        yield 'a list' => ['[]'];
        yield 'another shape' => ['{}'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unreadableAnswers')]
    public function testAWriteAnsweredWithA2xxThatCannotBeReadHasAnUnknownOutcomeAndItsKey(string $body): void
    {
        $http = new StubHttpClient(new Response(200, ['Content-Type' => 'application/json'], $body));

        try {
            (new Client('token', httpClient: $http))->strategies()->enable('strat-1');
            $this->fail('the call should have failed');
        } catch (TradersPostException $e) {
            $this->assertTrue($e->outcomeUnknown);
            $this->assertFalse($e->isRetryable());
            $this->assertSame($http->requests[0]->getHeaderLine('Idempotency-Key'), $e->idempotencyKey);
        }
    }

    public function testAReadOrAPreviewAnsweredWithAnUnreadable2xxHasNoUnknownOutcome(): void
    {
        $answer = new Response(200, ['Content-Type' => 'application/json'], '<html></html>');
        $client = new Client('token', httpClient: new StubHttpClient($answer, $answer));

        foreach ([static fn () => $client->account()->get(), static fn () => $client->strategies()->previewEnable('strat-1')] as $call) {
            try {
                $call();
                $this->fail('the call should have failed');
            } catch (TradersPostException $e) {
                $this->assertFalse($e->outcomeUnknown);
            }
        }
    }

    public function testAWriteCancelledByTheCallerIsASdkErrorWithAnUnknownOutcomeAndItsKey(): void
    {
        $cancelled = new \Amp\CancelledException();
        $http      = new StubHttpClient($cancelled);

        try {
            (new Client('token', httpClient: $http))->strategies()->enable('strat-1');
            $this->fail('the call should have failed');
        } catch (TradersPostException $e) {
            $this->assertTrue($e->outcomeUnknown);
            $this->assertFalse($e->isRetryable());
            $this->assertSame($http->requests[0]->getHeaderLine('Idempotency-Key'), $e->idempotencyKey);
            $this->assertSame($cancelled, $e->getPrevious());
        }

        // a read changes nothing: the cancellation goes on as it is
        $this->expectException(\Amp\CancelledException::class);
        (new Client('token', httpClient: new StubHttpClient($cancelled)))->account()->get();
    }

    public function testLocalMistakesAreOutsideTheApiBranch(): void
    {
        $this->assertNotInstanceOf(ApiErrorException::class, new ConfigurationException('x'));
        $this->assertNotInstanceOf(ApiErrorException::class, new InvalidArgumentException('x'));
        $this->assertInstanceOf(TradersPostException::class, new ConfigurationException('x'));
    }

    public function testAnIdOfAModelIsPassedBackAsItIsAString(): void
    {
        $other = '{"id":"9a4c2e17-3d58-4b60-a1f9-7c0e5d8b3a26","name":"Momentum"}';
        $http  = new StubHttpClient(new Response(200, [], self::ACCOUNT), new Response(200, [], $other));
        $client = new Client('token', httpClient: $http);

        $id = $client->account()->get()->getId();
        $this->assertIsString($id);
        $client->strategies()->get($id);

        $this->assertSame('https://api.traderspost.io/v1/strategies/' . $id, (string) $http->requests[1]->getUri());
    }

    public function testIsRetryableFollowsThePolicyOfTheMethod(): void
    {
        $write = new Client('token', httpClient: new StubHttpClient(new Response(504, [], '{}')));
        $read  = new Client('token', httpClient: new StubHttpClient(new Response(504, [], '{}')));
        $kept  = new Client('token', httpClient: new StubHttpClient(new Response(409, ['Idempotency-Key-Kept' => 'true'], '{}')));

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

    public function testAnArgumentTheClientRefusesIsAnInvalidArgumentExceptionAndNothingIsSent(): void
    {
        $http = new StubHttpClient();

        try {
            (new Client('token', httpClient: $http))->strategies()->list(limit: 1000);
            $this->fail('refused');
        } catch (InvalidArgumentException $e) {
            $this->assertNotInstanceOf(ApiErrorException::class, $e);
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

        new Client('token', timeout: -1.0);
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

    public function testAnOrderIsSentOnceWithItsQuantityAsAStringUnderAKey(): void
    {
        $limited = new Response(429, ['Retry-After' => '0'], '{"status":429,"code":"rate_limited","title":"Too many"}');
        $http    = new StubHttpClient($limited);
        $client  = new Client('token', httpClient: $http);

        try {
            $client->orders()->create('account-1', new CreateOrderInput(symbol: 'AAPL', side: OrderSide::BUY, quantity: '10.5', orderType: OrderType::MARKET));
            $this->fail('the call should have failed');
        } catch (RateLimitException $e) {
            $this->assertCount(1, $http->requests, 'the SDK never retries');
            $this->assertTrue($e->isRetryable(), 'a 429 is safe to repeat, with the same key');
        }

        $request = $http->requests[0];
        $this->assertNotSame('', $request->getHeaderLine('Idempotency-Key'));
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('10.5', json_decode((string) $request->getBody(), true)['quantity']);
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

    public function testAnOrderOrAPositionCloseIsAdvisedRetryableOnlyAfterA429(): void
    {
        $order = new CreateOrderInput(symbol: 'AAPL', side: OrderSide::BUY, orderType: OrderType::MARKET, quantity: '1');
        $busy  = ['Retry-After' => '0'];

        $http = new StubHttpClient(new Response(503, $busy, '{}'));
        try {
            (new Client('token', httpClient: $http))->orders()->create('acc', $order);
            $this->fail('refused');
        } catch (ServerException $e) {
            $this->assertCount(1, $http->requests);
            $this->assertFalse($e->isRetryable(), 'a 503 may have reached the broker');
        }

        $http = new StubHttpClient(new Response(503, $busy, '{}'));
        try {
            (new Client('token', httpClient: $http))->positions()->close('acc', 'AAPL');
            $this->fail('refused');
        } catch (ServerException $e) {
            $this->assertFalse($e->isRetryable());
        }

        $http = new StubHttpClient(new Response(429, $busy, '{}'));
        try {
            (new Client('token', httpClient: $http))->orders()->create('acc', $order);
            $this->fail('refused');
        } catch (RateLimitException $e) {
            $this->assertTrue($e->isRetryable());
        }

        $http = new StubHttpClient(new Response(503, $busy, '{}'));
        try {
            (new Client('token', httpClient: $http))->strategies()->enable('s');
            $this->fail('refused');
        } catch (ServerException $e) {
            $this->assertTrue($e->isRetryable(), 'an ordinary write is safe to repeat after a 503 with Retry-After');
            $this->assertCount(1, $http->requests);
        }
    }

    public function testEachFailureOfAReadIsRaisedOnceAndAdvisedRetryable(): void
    {
        foreach ([502, 504] as $status) {
            $http = new StubHttpClient(new Response($status, [], '{}'));

            try {
                (new Client('token', httpClient: $http))->account()->get();
                $this->fail('the call should have failed');
            } catch (ServerException $e) {
                $this->assertCount(1, $http->requests, (string) $status);
                $this->assertTrue($e->isRetryable());
            }
        }
    }

    public function testAConnectionFailureIsRaisedOnceWithItsCauseAndAdviceByWhetherTheRequestWasSent(): void
    {
        $request = new \GuzzleHttp\Psr7\Request('POST', '/');
        $timeout = new \GuzzleHttp\Exception\ConnectException('cURL error 28: Operation timed out after 30000 ms', $request, null, ['errno' => 28]);
        $refused = new \GuzzleHttp\Exception\ConnectException('cURL error 7: Failed to connect', $request, null, ['errno' => 7]);

        $http = new StubHttpClient($timeout);

        try {
            (new Client('token', httpClient: $http))->strategies()->enable('strat-1');
            $this->fail('the call should have failed');
        } catch (TimeoutException $e) {
            $this->assertCount(1, $http->requests);
            $this->assertFalse($e->isRetryable(), 'a timeout may have applied the write');
            $this->assertTrue($e->outcomeUnknown);
            $this->assertSame($timeout, $e->getPrevious());
            $this->assertSame($http->requests[0]->getHeaderLine('Idempotency-Key'), $e->idempotencyKey);
        }

        $http = new StubHttpClient($refused);

        try {
            (new Client('token', httpClient: $http))->strategies()->enable('strat-1');
            $this->fail('the call should have failed');
        } catch (ConnectionException $e) {
            $this->assertCount(1, $http->requests);
            $this->assertTrue($e->isRetryable(), 'nothing was sent');
            $this->assertSame($refused, $e->getPrevious());
        }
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

    public function testNoAnswerToAReadIsReportedAsAConnectionExceptionWithItsCause(): void
    {
        $down   = new class ('refused') extends \RuntimeException implements NetworkExceptionInterface {
            public function getRequest(): RequestInterface
            {
                return new \GuzzleHttp\Psr7\Request('GET', '/');
            }
        };
        $http   = new StubHttpClient($down);
        $client = new Client('token', httpClient: $http);

        try {
            $client->account()->get();
            $this->fail('the call should have failed');
        } catch (ConnectionException $e) {
            $this->assertCount(1, $http->requests, 'the SDK never retries');
            $this->assertTrue($e->isRetryable());
            $this->assertFalse($e->outcomeUnknown);
            $this->assertSame($down, $e->getPrevious());
            $this->assertNull($e->idempotencyKey);
        }
    }

    public function testARateLimitIsRaisedOnceWithWhatItAsked(): void
    {
        $http   = new StubHttpClient(new Response(429, ['Retry-After' => '7'], '{"status":429,"code":"rate_limited","title":"Too many","detail":"Slow down."}'));
        $client = new Client('token', httpClient: $http);

        try {
            $client->account()->get();
            $this->fail('the call should have failed');
        } catch (RateLimitException $e) {
            $this->assertCount(1, $http->requests);
            $this->assertSame(7.0, $e->retryAfter);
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
            $client->orders()->create('account-1', new CreateOrderInput(symbol: 'AAPL', side: OrderSide::BUY, quantity: '1', orderType: OrderType::MARKET));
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

    public function testACallWithItsOwnTimeoutFollowsNoRedirectSoAWriteIsNeverSentAgain(): void
    {
        $sent = new MockHandler([new Response(307, ['Location' => 'https://elsewhere.test/v1/again']), new Response(200, [], '{}')]);
        $http = new \GuzzleHttp\Client(['handler' => HandlerStack::create($sent)]);

        try {
            (new Client('token', httpClient: $http))->orders()->cancelAll('account', options: new RequestOptions(timeout: 5.0));
            $this->fail('the redirect is not an answer');
        } catch (ApiErrorException $e) {
            $this->assertSame(307, $e->status);
        }

        $this->assertCount(1, $sent, 'the second answer was never asked for');
    }

    public function testATypeErrorOfAHookAfterAnAppliedWriteIsNotAnArgumentThatWasRefused(): void
    {
        $http   = new StubHttpClient(new Response(200, [], '{"dry_run":false,"result":{},"preview":null}'));
        $client = new Client('token', httpClient: $http, onResponse: static function (): void {
            throw new TypeError('a mistake in the hook');
        });

        try {
            $client->orders()->cancelAll('account', options: new RequestOptions(idempotencyKey: 'k'));
            $this->fail('the hook threw');
        } catch (TradersPostException $e) {
            $this->assertTrue($e->outcomeUnknown, $e::class);
            $this->assertSame('k', $e->idempotencyKey);
        }
    }

    public function testAnEmptyListFilterIsRefusedSoItNeverMeansEverything(): void
    {
        $http   = new StubHttpClient();
        $client = new Client('token', httpClient: $http);
        $calls  = [
            static fn () => $client->orders()->cancelAll('account', symbols: []),
            static fn () => $client->orders()->previewCancelAll('account', assetClasses: []),
            static fn () => $client->positions()->closeAll('account', symbols: ''),
            static fn () => $client->positions()->closeAll('account', assetClasses: ['']),
            static fn () => $client->positions()->previewCloseAll('account', symbols: []),
        ];

        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('an empty filter was accepted');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('is empty', $e->getMessage());
            }
        }

        $this->assertSame([], $http->requests, 'nothing was sent');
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
