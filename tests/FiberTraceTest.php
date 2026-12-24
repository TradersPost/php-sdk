<?php

declare(strict_types=1);

namespace TradersPost\Tests;

use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Psr7\PsrAdapter;
use Amp\Http\Client\Psr7\PsrHttpClient;
use Amp\Socket\ServerSocket;
use GuzzleHttp\Psr7\HttpFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;
use TradersPost\Client;
use TradersPost\OAuth\OAuth;
use TradersPost\Streaming\AmpConnector;
use TradersPost\Streaming\Message\Reconnecting;
use TradersPost\Streaming\SessionOpener;
use TradersPost\Streaming\Stream;
use TradersPost\Streaming\StreamException;
use TradersPost\Streaming\StreamOptions;
use TradersPost\Streaming\Subscription;
use TradersPost\Tests\Streaming\FakeClock;

use function Amp\async;
use function Amp\delay;
use function Amp\Socket\listen;

/**
 * In a fiber, PHP records in every trace what the fiber was last resumed with: an HTTP library's response or exception, which holds the
 * request and its secret. No error of this SDK may be created while that is on the stack. Every secret is `HIDEME...` here.
 */
final class FiberTraceTest extends TestCase
{
    private ?ServerSocket $server = null;

    protected function setUp(): void
    {
        if (PHP_VERSION_ID < 80200) {
            $this->markTestSkipped('PHP 8.1 has no #[\SensitiveParameter].');
        }
    }

    protected function tearDown(): void
    {
        $this->server?->close();
    }

    /** @return iterable<string, array{?string}> what the server answers, after it read the request; null hangs up without an answer */
    public static function answers(): iterable
    {
        $json = static fn (string $status, string $body): string => "HTTP/1.1 $status\r\nContent-Type: application/json\r\nContent-Length: " . \strlen($body) . "\r\nConnection: close\r\n\r\n" . $body;

        yield 'no answer' => [null];
        yield 'refused' => [$json('401 Unauthorized', '{"status":401,"error":"invalid_grant"}')];
        yield 'a server error' => [$json('503 Unavailable', '{"status":503}')];
        yield 'unreadable' => [$json('201 Created', '{"ticket":"HIDEME-body","endpoints":7}')];
        yield 'not JSON' => [$json('200 OK', '"HIDEME-body"')];
        yield 'cut off' => ["HTTP/1.1 200 OK\r\nContent-Length: 500\r\n\r\n{\"ticket\":\"HIDEME-body"];
    }

    #[DataProvider('answers')]
    public function testASessionCall(?string $answer): void
    {
        $url    = $this->serve($answer);
        $opener = new SessionOpener((new Client('HIDEME-token', baseUrl: $url))->streamingSession());

        $this->assertNoSecret(static fn () => $opener->open());
    }

    #[DataProvider('answers')]
    public function testAHandshake(?string $answer): void
    {
        $url = str_replace('http', 'ws', $this->serve($answer));

        $this->assertNoSecret(static fn () => (new AmpConnector())->connect($url, 'HIDEME-ticket', 'traderspost.v1'));
    }

    #[DataProvider('answers')]
    public function testACallThroughAnAmphpClient(?string $answer): void
    {
        $client = new Client('HIDEME-token', baseUrl: $this->serve($answer), httpClient: self::psr());

        $this->assertNoSecret(static fn () => $client->strategies()->rotateWebhook('id'));
    }

    #[DataProvider('answers')]
    public function testAnOAuthCallThroughAnAmphpClient(?string $answer): void
    {
        $oauth = new OAuth($this->serve($answer), 'app-1', 'HIDEME-client', httpClient: self::psr());

        $this->assertNoSecret(static fn () => $oauth->refresh('HIDEME-refresh'));
    }

    public function testATokenProviderThatWaits(): void
    {
        $provider = static fn (): string => async(static function (): string {
            delay(0.001);

            return 'HIDEME-token';
        })->await();
        $client = new Client(baseUrl: 'http://127.0.0.1:1', tokenProvider: $provider);

        $this->assertNoSecret(static fn () => $client->strategies()->rotateWebhook('id'));
        $this->assertNoSecret(static fn () => $client->account()->get());
        // a server that hangs up
        $session = new Client(baseUrl: $this->serve(null), tokenProvider: $provider);
        $this->assertNoSecret(static fn () => (new SessionOpener($session->streamingSession()))->open());
    }

    public function testAStreamWhoseHandshakeIsRefused(): void
    {
        foreach (['401 Unauthorized' => 'HTTP 401', 'dropped' => 'connection failed'] as $status => $said) {
            $url     = str_replace('http', 'ws', $this->serve($status === 'dropped' ? null : "HTTP/1.1 $status\r\nContent-Length: 0\r\nConnection: close\r\n\r\n"));
            $session = (new Client('t', httpClient: new StubHttpClient(new \GuzzleHttp\Psr7\Response(200, [], (string) json_encode(['subprotocol' => 'traderspost.v1', 'endpoints' => ['market' => ['url' => $url, 'ticket' => 'HIDEME-ticket']]])))))->streaming()->open();
            $stream  = new Stream(static fn () => $session, [Subscription::quotes(['AAPL'])], new StreamOptions(maxAttempts: 1, random: static fn (): float => 0.0), new AmpConnector(), new FakeClock());
            $errors  = [];

            try {
                foreach ($stream as $message) {
                    if ($message instanceof Reconnecting && $message->error() !== null) {
                        $errors[] = $message->error();
                    }
                }
            } catch (StreamException $e) {
                $errors[] = $e;
            }

            $this->assertNotEmpty($errors, $said);

            foreach ($errors as $error) {
                $this->assertHidden($error);
            }

            $this->server?->close();
        }
    }

    private static function psr(): PsrHttpClient
    {
        return new PsrHttpClient((new HttpClientBuilder())->followRedirects(0)->retry(0)->build(), new PsrAdapter(new HttpFactory(), new HttpFactory()));
    }

    private function serve(?string $answer): string
    {
        $this->server = $server = listen('127.0.0.1:0');
        async(static function () use ($server, $answer): void {
            while ($socket = $server->accept()) {
                $socket->read();

                if ($answer !== null) {
                    $socket->write($answer);
                }

                $socket->close();
            }
        })->ignore();

        return 'http://' . $server->getAddress()->toString();
    }

    /** @param \Closure(): mixed $call */
    private function assertNoSecret(\Closure $call): void
    {
        try {
            async($call)->await();
        } catch (Throwable $e) {
            $this->assertHidden($e);

            return;
        }

        $this->addToAssertionCount(1);
    }

    private function assertHidden(Throwable $error): void
    {
        for ($e = $error; $e !== null; $e = $e->getPrevious()) {
            // the frames of the tests themselves hold what the tests made
            $frames = array_filter($e->getTrace(), static fn (array $f): bool => preg_match('/^(PHPUnit|TradersPost\\\\Tests)\\\\/', $f['class'] ?? $f['function']) !== 1);
            $shown  = (string) $e . print_r(array_column($frames, 'args'), true);
            $at     = strpos($shown, 'HIDEME');

            $this->assertFalse($at, $e::class . ' ' . $e->getMessage() . ': ' . ($at === false ? '' : substr($shown, max(0, $at - 900), 940)));
        }
    }
}
