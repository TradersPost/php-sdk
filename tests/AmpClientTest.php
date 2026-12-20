<?php

declare(strict_types=1);

namespace TradersPost\Tests;

use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Psr7\PsrAdapter;
use Amp\Http\Client\Psr7\PsrHttpClient;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use GuzzleHttp\Psr7\HttpFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Revolt\EventLoop;
use TradersPost\Client;
use TradersPost\Exception\ConnectionException;

use function Amp\async;
use function Amp\delay;

/** The client on amphp: the PSR-18 adapter of amphp's HTTP client and an `Amp\delay` sleeper keep the event loop running during a call and during a back-off. */
final class AmpClientTest extends TestCase
{
    private SocketHttpServer $server;

    private int $port = 0;

    /** @var list<int> the statuses to answer first, one per request, then 200 */
    private array $statuses = [];

    private int $requests = 0;

    protected function setUp(): void
    {
        $this->requests = 0;
        $this->server = SocketHttpServer::createForDirectAccess(new NullLogger());
        $this->server->expose('127.0.0.1:0');
        $this->server->start(new ClosureRequestHandler(function (Request $request): Response {
            $status = $this->statuses[$this->requests++] ?? 200;

            if ($status !== 200) {
                return new Response($status, ['content-type' => 'application/problem+json', 'retry-after' => '1'], '{"status":' . $status . ',"code":"rate_limited","detail":"Slow down."}');
            }

            return new Response(200, ['content-type' => 'application/json'], '{"id":"9a4c2e17-3d58-4b60-a1f9-7c0e5d8b3a26","name":"Wage Capital","is_active":true}');
        }), new DefaultErrorHandler());
        $this->port = $this->server->getServers()[0]->getAddress()->getPort();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    public function testACallAndItsBackOffNeverBlockTheEventLoop(): void
    {
        $this->statuses = [429, 429];
        $waits = [];
        $ticks = 0;
        $ticker = EventLoop::repeat(0.005, static function () use (&$ticks): void {
            ++$ticks;
        });

        $client = new Client(
            token: 'test-token',
            baseUrl: 'http://127.0.0.1:' . $this->port,
            httpClient: new PsrHttpClient(HttpClientBuilder::buildDefault(), new PsrAdapter(new HttpFactory(), new HttpFactory())),
            sleeper: static function (float $seconds) use (&$waits): void {
                $waits[] = $seconds;
                delay(0.05); // the wait of this call, however long the API asked for
            },
        );

        $account = async(static fn () => $client->account()->get())->await();
        EventLoop::cancel($ticker);

        self::assertSame('Wage Capital', $account->getName());
        self::assertSame(3, $this->requests, 'two 429 answers and the one that worked');
        self::assertSame([1.0, 1.0], $waits, 'the Retry-After the API sent, handed to the sleeper');
        self::assertGreaterThan(10, $ticks, 'the loop kept running while the call and the waits were pending');
    }

    public function testAConnectFailureOfTheAmpAdapterIsRetriedForAReadAndNeverForAWrite(): void
    {
        $calls = [];
        $failing = new class ($calls) implements \Psr\Http\Client\ClientInterface {
            /** @param list<string> $calls */
            public function __construct(public array &$calls)
            {
            }

            public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                $this->calls[] = $request->getMethod();

                throw new \Amp\Http\Client\Psr7\PsrNetworkException('Connection refused', $request);
            }
        };
        $client = new Client(token: 'test-token', baseUrl: 'http://127.0.0.1:1', httpClient: $failing, maxRetries: 2, sleeper: static function (): void {
        });

        try {
            $client->strategies()->enable('strategy-id');
            self::fail('Expected a ConnectionException.');
        } catch (ConnectionException $e) {
            self::assertFalse($e->isRetryable(), 'a write is retried only when Guzzle says the request was never sent');
        }

        self::assertSame(['POST'], $calls);

        try {
            $client->account()->get();
            self::fail('Expected a ConnectionException.');
        } catch (ConnectionException) {
            // after the retries
        }

        self::assertSame(['POST', 'GET', 'GET', 'GET'], $calls);
    }
}
