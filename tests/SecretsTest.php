<?php

declare(strict_types=1);

namespace TradersPost\Tests;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface as PsrClient;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use TradersPost\Client;
use TradersPost\Exception\ApiErrorException;
use TradersPost\Exception\ConfigurationException;
use TradersPost\Exception\ConnectionException;
use TradersPost\Exception\TradersPostException;
use TradersPost\Exception\TransportError;
use TradersPost\OAuth\OAuth;
use TradersPost\OAuth\OAuthException;
use TradersPost\OAuth\OAuthMetadata;
use TradersPost\Streaming\SessionOpener;

/** The token and the answers that hold a secret reach no dump, trace or error. */
final class SecretsTest extends TestCase
{
    private const TOKEN = 'tp_live_SECRET_token_123';

    private const URL = 'https://webhooks.traderspost.io/trading/webhook/SECRET';

    public function testNoDumpOfTheClientOrAResourceHoldsTheToken(): void
    {
        $token   = self::TOKEN;
        $clients = ['token' => new Client($token), 'environment' => Client::fromEnv($token), 'provider' => new Client(tokenProvider: static fn (): string => $token)];
        $groups  = ['account', 'brokers', 'connectionAccounts', 'connections', 'options', 'orders', 'positions', 'quotes', 'signals', 'strategies', 'streaming', 'subscriptions', 'tickers', 'trades'];

        foreach ($clients as $kind => $client) {
            foreach ($groups as $group) {
                $this->assertStringNotContainsString('SECRET', Dumps::of($client->{$group}()), $kind . ' ' . $group);
            }

            $this->assertStringNotContainsString('SECRET', Dumps::of($client), $kind);
            $this->assertStringNotContainsString('SECRET', Dumps::of($client->streamingSession()), $kind);
        }
    }

    public function testTheTokenIsStillSent(): void
    {
        $http = new StubHttpClient(new Response(200, [], '{}'));

        try {
            (new Client(self::TOKEN, httpClient: $http))->account()->get();
        } catch (ApiErrorException) {
        }

        $this->assertSame('Bearer ' . self::TOKEN, $http->requests[0]->getHeaderLine('Authorization'));
    }

    public function testAClientThatCannotBeBuiltDoesNotTraceTheToken(): void
    {
        if (PHP_VERSION_ID < 80200) {
            $this->markTestSkipped('PHP 8.1 has no #[\\SensitiveParameter].');
        }

        $builds = [
            static fn () => new Client(self::TOKEN, timeout: -1.0),
            static fn () => Client::fromEnv(self::TOKEN, timeout: -1.0),
            static fn () => new Client(self::TOKEN, baseUrl: 'https://user:SECRETpassword@api.example.com'),
            static fn () => new Client(self::TOKEN, gatewayUrl: 'https://user:SECRETpassword@gateway.example.com'),
        ];

        foreach ($builds as $build) {
            try {
                $build();
                $this->fail('the client should be refused');
            } catch (ConfigurationException $e) {
                $this->assertStringNotContainsString('SECRET', Dumps::of($e));
                $this->assertStringNotContainsString('tp_live_', Dumps::of($e));
            }
        }
    }

    public function testAConnectionErrorCarriesTheTokenNowhere(): void
    {
        if (PHP_VERSION_ID < 80200) {
            $this->markTestSkipped('PHP 8.1 has no #[\\SensitiveParameter].');
        }

        $carrying = new class () implements PsrClient {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw new ConnectException('cURL error 7: refused for https://user:SECRETpassword@proxy.example', $request, handlerContext: ['errno' => 7]);
            }
        };
        $clients = [
            'the default client' => new Client(self::TOKEN, baseUrl: 'http://127.0.0.1:1'),
            'a client that keeps the request' => new Client(self::TOKEN, baseUrl: 'http://127.0.0.1:1', httpClient: $carrying),
            'a token provider' => new Client(baseUrl: 'http://127.0.0.1:1', tokenProvider: static fn (): string => 'tp_live_SECRET_provided'),
        ];
        $calls = [
            'a read' => static fn (Client $c) => $c->account()->get(),
            'a write' => static fn (Client $c) => $c->orders()->cancel('account', 'order'),
            'a streaming session' => static fn (Client $c) => (new SessionOpener($c->streamingSession()))->open(),
        ];

        foreach ($clients as $kind => $client) {
            foreach ($calls as $name => $call) {
                try {
                    $call($client);
                    $this->fail($kind . ', ' . $name . ': should fail');
                } catch (ConnectionException $e) {
                    $dump = Dumps::of($e) . print_r($e, true) . @var_export($e->getPrevious(), true);
                    $this->assertStringNotContainsString('SECRET', $dump, $kind . ', ' . $name);
                    $this->assertInstanceOf(TransportError::class, $e->getPrevious(), $kind . ', ' . $name);
                }
            }
        }
    }

    public function testTheCauseKeepsTheClassTheMessageAndTheErrnoOfTheClientsException(): void
    {
        $request = new Request('GET', 'https://api.example');
        $down    = new ConnectException('cURL error 7: refused for https://user:pw@proxy.example', $request, handlerContext: ['errno' => 7, 'local_port' => -1]);
        $http    = new StubHttpClient($down);

        try {
            StubHttpClient::asTheDefaultClient(new Client('t', httpClient: $http))->orders()->cancel('account', 'order');
            $this->fail('the call should fail');
        } catch (ConnectionException $e) {
            $cause = $e->getPrevious();
            $this->assertInstanceOf(TransportError::class, $cause);
            $this->assertSame(ConnectException::class, $cause->class);
            $this->assertSame(7, $cause->errno);
            $this->assertSame(ConnectException::class . ': cURL error 7: refused for https://proxy.example', $cause->getMessage());
            $this->assertStringNotContainsString('user:pw', $e->getMessage());
            $this->assertTrue($e->isRetryable(), 'still read as not sent');
            $this->assertFalse($e->outcomeUnknown);
        }
    }

    public function testNoDumpOfTheOAuthHelpersHoldsASecret(): void
    {
        $oauth = new OAuth('https://api.example', 'app-1', 'HIDEME-client');

        foreach ([$oauth, $oauth->withMetadata(new OAuthMetadata('https://api.example', '', '', '')), clone $oauth] as $helpers) {
            $this->assertStringNotContainsString('HIDEME', Dumps::of($helpers));
        }
    }

    public function testAnOAuthFailureCarriesNoSecretInItsTrace(): void
    {
        if (PHP_VERSION_ID < 80200) {
            $this->markTestSkipped('PHP 8.1 has no #[\\SensitiveParameter].');
        }

        $secret   = 'HIDEME-client';
        $verifier = str_repeat('HIDEMEverifier', 4);
        $refused  = static fn (): OAuth => new OAuth('https://api.example', 'app-1', $secret, httpClient: new StubHttpClient(new Response(400, [], '{"error":"invalid_grant"}')));
        $down     = static fn (): OAuth => new OAuth('https://api.example', 'app-1', $secret, httpClient: new StubHttpClient(new ConnectException('refused', new Request('GET', 'https://api.example'))));
        $calls    = [
            static fn () => new OAuth('https://api.example', 'app-1', $secret, timeout: -1.0),
            static fn () => new OAuth('https://user:HIDEMEpassword@api.example', 'app-1', $secret),
            static fn () => new OAuth('https://api.example', 'app-1', $secret, tokenEndpoint: 'https://user:HIDEMEpassword@api.example/token'),
        ];

        foreach ([$refused, $down] as $oauth) {
            $calls[] = static fn () => $oauth()->exchange('HIDEME-code', 'https://app.example/cb', $verifier);
            $calls[] = static fn () => $oauth()->refresh('HIDEME-refresh');
            $calls[] = static fn () => $oauth()->register('app', ['https://app.example/cb']);
        }

        foreach ($calls as $i => $call) {
            try {
                $call();
                $this->fail($i . ': should fail');
            } catch (TradersPostException | OAuthException $e) {
                $this->assertStringNotContainsString('HIDEME', Dumps::of($e), (string) $i);
            }
        }
    }

    public function testAnOperationThatAnswersASecretKeepsNoBodyOfASuccessOnAnyError(): void
    {
        $url   = self::URL;
        $calls = [
            'rotate' => static fn (Client $c) => $c->strategies()->rotateWebhook('id'),
            'webhook' => static fn (Client $c) => $c->strategies()->getWebhook('id'),
            'session' => static fn (Client $c) => $c->streaming()->open(),
        ];
        $answers = [
            'a callback that throws' => [json_encode(['dry_run' => false, 'result' => ['url' => $url]]), true],
            'not JSON' => ['{"url": "' . $url, false],
            'the wrong shape' => [json_encode(['url' => ['a' => 'SECRET'], 'result' => ['url' => ['a' => 'SECRET']], 'subprotocol' => ['a' => 'SECRET']]), false],
        ];

        foreach ($calls as $name => $call) {
            foreach ($answers as $case => [$body, $throws]) {
                $client = new Client('t', httpClient: new StubHttpClient(new Response(200, [], (string) $body)), onResponse: $throws ? static fn () => throw new \RuntimeException('the logger is down') : null);

                try {
                    $call($client);

                    // a getter answers a body this test does not refuse; a write's callback always fails it
                    if ($throws && $name === 'webhook') {
                        continue;
                    }

                    $this->fail($name . ', ' . $case . ': should fail');
                } catch (ApiErrorException $e) {
                    $this->assertSame('', $e->body, $name . ', ' . $case);
                    $this->assertStringContainsString('body was left out', $e->getMessage(), $name . ', ' . $case);
                    $this->assertStringNotContainsString('SECRET', (string) $e . print_r($e->getPrevious(), true), $name . ', ' . $case);
                } catch (\RuntimeException $e) {
                    $this->assertSame('the logger is down', $e->getMessage(), $name . ', ' . $case);
                }
            }
        }
    }

    public function testEveryOtherOperationKeepsTheBodyOfASuccessItCannotUse(): void
    {
        $answers = [
            'a callback that throws' => ['{"result":{"status":"ok"}}', static fn () => throw new \RuntimeException('the logger is down')],
            'not JSON' => ['<html>proxy</html>', null],
            'the wrong shape' => ['{"result":5}', null],
        ];

        foreach ($answers as $case => [$body, $onResponse]) {
            try {
                (new Client('t', httpClient: new StubHttpClient(new Response(200, [], $body)), onResponse: $onResponse))->orders()->cancel('account', 'order');
                $this->fail($case . ': should fail');
            } catch (ApiErrorException $e) {
                $this->assertSame($body, $e->body, $case);
                $this->assertStringNotContainsString($body, $e->getMessage(), $case);
            }
        }
    }

    public function testARotationDoesNotKeepWhatACallbackThrows(): void
    {
        if (PHP_VERSION_ID < 80200) {
            $this->markTestSkipped('PHP 8.1 has no #[\SensitiveParameter].');
        }

        $http = new StubHttpClient(new Response(200, [], '{"dry_run":false,"preview":null,"result":{"webhook_id":"w","url":"https://example.test/HIDEME"}}'));

        try {
            (new Client('t', httpClient: $http, onResponse: static fn ($response) => throw new \RuntimeException('could not log ' . $response->getBody())))->strategies()->rotateWebhook('strategy');
            $this->fail('should fail');
        } catch (\TradersPost\Exception\ApiErrorException $e) {
            $this->assertFalse(str_contains(print_r(array_column($e->getTrace(), 'args'), true), 'HIDEME'), 'the trace holds the URL');
        }
    }
}

