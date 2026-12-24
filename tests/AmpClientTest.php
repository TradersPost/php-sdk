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
use TradersPost\Exception\RateLimitException;

use function Amp\async;
use function Amp\delay;

/** The client on amphp: the PSR-18 adapter of amphp's HTTP client and keeps the event loop running during a call and while the caller waits to repeat it. */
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

    public function testACallAndTheWaitOfItsCallerNeverBlockTheEventLoop(): void
    {
        $this->statuses = [429];
        $ticks = 0;
        $ticker = EventLoop::repeat(0.005, static function () use (&$ticks): void {
            ++$ticks;
        });

        $client = new Client(
            token: 'test-token',
            baseUrl: 'http://127.0.0.1:' . $this->port,
            httpClient: new PsrHttpClient((new HttpClientBuilder())->followRedirects(0)->retry(0)->build(), new PsrAdapter(new HttpFactory(), new HttpFactory())),
        );

        $account = async(static function () use ($client) {
            try {
                return $client->account()->get();
            } catch (RateLimitException $e) {
                self::assertSame(1.0, $e->retryAfter, 'the Retry-After the API sent');
                delay(0.1); // the caller's own wait, however long the API asked for

                return $client->account()->get();
            }
        })->await();
        EventLoop::cancel($ticker);

        self::assertSame('Wage Capital', $account->getName());
        self::assertSame(2, $this->requests, 'the 429 and the call of the caller: the SDK sent no third');
        self::assertGreaterThan(10, $ticks, 'the loop kept running while the call and the wait were pending');
    }

    public function testAnErrorAnswerTheAmpClientCannotInflateKeepsItsStatus(): void
    {
        $answer = "HTTP/1.1 503 X\r\nContent-Encoding: gzip\r\nRetry-After: 30\r\nContent-Length: 10\r\nConnection: close\r\n\r\nplain text";
        $process = proc_open([PHP_BINARY, __DIR__ . '/Support/raw-server.php', base64_encode($answer)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);

        try {
            $client = new Client(
                token: 'test-token',
                baseUrl: 'http://127.0.0.1:' . (int) trim((string) fgets($pipes[1])),
                httpClient: new PsrHttpClient((new HttpClientBuilder())->followRedirects(0)->retry(0)->build(), new PsrAdapter(new HttpFactory(), new HttpFactory())),
            );
            $client->strategies()->enable('strategy');
            $this->fail('the call should fail');
        } catch (\TradersPost\Exception\ServerException $e) {
            self::assertSame([503, false, true], [$e->status, $e->isRetryable(), $e->outcomeUnknown]);
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
    }

    public function testAConnectFailureOfTheAmpAdapterIsRaisedOnceForAReadAndForAWrite(): void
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
        $client = new Client(token: 'test-token', baseUrl: 'http://127.0.0.1:1', httpClient: $failing);

        try {
            $client->strategies()->enable('strategy-id');
            self::fail('Expected a ConnectionException.');
        } catch (ConnectionException $e) {
            self::assertFalse($e->isRetryable(), 'a write that may have been sent is not advised retryable');
        }

        self::assertSame(['POST'], $calls);

        try {
            $client->account()->get();
            self::fail('Expected a ConnectionException.');
        } catch (ConnectionException) {
            // no retry
        }

        self::assertSame(['POST', 'GET'], $calls);
    }
}
