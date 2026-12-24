<?php

declare(strict_types=1);

namespace TradersPost\Tests;

use Amp\Http\Client\Connection\DefaultConnectionFactory;
use Amp\Http\Client\Connection\UnlimitedConnectionPool;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Socket\ClientTlsContext;
use Amp\Socket\ConnectContext;
use GuzzleHttp\Client as Guzzle;
use PHPUnit\Framework\TestCase;
use TradersPost\Client;
use TradersPost\Exception\ConfigurationException;
use TradersPost\Exception\ConnectionException;
use TradersPost\OAuth\OAuth;
use TradersPost\Streaming\Message\Message;
use TradersPost\Streaming\Message\Quote;
use TradersPost\Streaming\Stream;
use TradersPost\Streaming\StreamOptions;
use TradersPost\Streaming\Subscription;
use TradersPost\Tests\Streaming\AmpGateway;
use TradersPost\Tests\Streaming\FakeClock;
use TradersPost\Tests\Streaming\LoopGuards;
use TradersPost\Tests\Streaming\SessionServer;
use TradersPost\Tests\Support\TestCa;

/**
 * A development stack with its own certificate authority: the one supported way to trust it, a client you give the CA (Guzzle `verify`
 * for the calls, an `Amp\Http\Client\HttpClient` with the CA for the stream), against local TLS servers signed by a throwaway CA.
 */
final class PrivateCaTest extends TestCase
{
    use LoopGuards;

    private const ACCOUNT = '{"id":"9a4c2e17-3d58-4b60-a1f9-7c0e5d8b3a26","name":"Wage Capital","status":"paid","timezone":"America/New_York","is_active":true}';

    private TestCa $ca;

    /** @var resource|null */
    private $process;

    protected function setUp(): void
    {
        $this->ca = new TestCa();
    }

    protected function tearDown(): void
    {
        $this->cancelGuards();

        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
    }

    public function testTheCallsTrustAPrivateCaGivenToTheHttpClientAndRefuseItOtherwise(): void
    {
        $port = $this->httpsServer(2);
        $url  = 'https://127.0.0.1:' . $port;

        $trusting = new Client('token', $url, httpClient: new Guzzle(['verify' => $this->ca->caFile, 'timeout' => 10]));
        $this->assertSame('Wage Capital', $trusting->account()->get()->getName());

        $this->process = null;
        $port = $this->httpsServer(2);

        try {
            (new Client('token', 'https://127.0.0.1:' . $port, httpClient: new Guzzle(['timeout' => 10])))->account()->get();
            $this->fail('the system CA bundle does not know the private CA');
        } catch (ConnectionException $e) {
            $this->assertStringContainsString('certificate', strtolower($e->getMessage()));
        }
    }

    public function testTheStreamTrustsAPrivateCaForTheSessionCallAndTheWebSocketAndTakesTheGatewayOfTheClient(): void
    {
        $gateway = new AmpGateway();
        $gateway->certificate = $this->ca->server;
        $gateway->start();
        $sessions = new SessionServer('wss://localhost.invalid/stream/market');
        $sessions->certificate = $this->ca->server;
        $sessions->start();

        try {
            $tls  = (new ClientTlsContext(''))->withCaFile($this->ca->caFile);
            $http = (new HttpClientBuilder())
                ->usingPool(new UnlimitedConnectionPool(new DefaultConnectionFactory(connectContext: (new ConnectContext())->withTlsContext($tls))))
                ->build();
            // the session names a gateway nobody listens on; the client's gateway URL moves the socket to the local one
            $client = new Client('token', $sessions->baseUrl(), httpClient: new Guzzle(), gatewayUrl: 'https://127.0.0.1:' . $gateway->port);

            $stream = Stream::open($client, [Subscription::quotes(['AAPL'])], new StreamOptions(pingInterval: 5.0), httpClient: $http);
            $this->guard(10.0, $stream->stop(...));
            $quote = null;

            $seen = [];

            foreach ($stream->messages() as $message) {
                $seen[] = $message::class;

                if ($message instanceof Quote) {
                    $quote = $message;
                    $stream->stop();
                }
            }

            $this->assertInstanceOf(Quote::class, $quote, 'the socket got through TLS: ' . implode(',', $seen));
            $this->assertCount(1, $sessions->requests, 'so did the session call');
            $this->assertCount(1, $gateway->connections);

            // without the CA the very same stream is refused at the TLS handshake
            $untrusting = Stream::open($client, [Subscription::quotes(['AAPL'])], new StreamOptions(maxAttempts: 1), clock: new FakeClock()); // the back-off takes no time
            $this->guard(10.0, $untrusting->stop(...));
            $reached = false;

            try {
                foreach ($untrusting->messages() as $message) {
                    $reached = $reached || $message instanceof Quote;
                }
            } catch (\TradersPost\Streaming\StreamException) {
                $this->addToAssertionCount(1);
            }

            $this->assertFalse($reached, 'a private CA is not trusted unless the client is told');
        } finally {
            $sessions->stop();
            $gateway->stop();
        }
    }

    public function testTheCaFileOfTheClientIsTrustedByTheCallsTheOAuthHelpersAndTheStream(): void
    {
        $port = $this->httpsServer(2);
        $this->assertSame('Wage Capital', (new Client('token', 'https://127.0.0.1:' . $port, caFile: $this->ca->caFile))->account()->get()->getName());

        $port    = $this->httpsServer(2);
        $oauth   = new OAuth('https://127.0.0.1:' . $port, clientId: 'app', caFile: $this->ca->caFile);
        $this->assertSame([], $oauth->protectedResource()->authorizationServers);

        $gateway = new AmpGateway();
        $gateway->certificate = $this->ca->server;
        $gateway->start();
        $sessions = new SessionServer('wss://localhost.invalid/stream/market');
        $sessions->certificate = $this->ca->server;
        $sessions->start();

        try {
            $client = new Client('token', $sessions->baseUrl(), gatewayUrl: 'https://127.0.0.1:' . $gateway->port, caFile: $this->ca->caFile);
            $stream = Stream::open($client, [Subscription::quotes(['AAPL'])], new StreamOptions(pingInterval: 5.0));
            $this->guard(10.0, $stream->stop(...));
            $quote = null;

            foreach ($stream->messages() as $message) {
                if ($message instanceof Quote) {
                    $quote = $message;
                    $stream->stop();
                }
            }

            $this->assertInstanceOf(Quote::class, $quote);
            $this->assertCount(1, $sessions->requests);
        } finally {
            $sessions->stop();
            $gateway->stop();
        }
    }

    public function testACaFileWithNoCertificateIsRefusedWhenTheClientIsBuilt(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ca');

        try {
            foreach (['', 'not a certificate', "-----BEGIN PRIVATE KEY-----\nabc\n-----END PRIVATE KEY-----\n"] as $content) {
                file_put_contents($file, $content);

                foreach ([static fn () => new Client('token', caFile: $file), static fn () => new OAuth(caFile: $file)] as $build) {
                    try {
                        $build();
                        $this->fail('accepted: ' . $content);
                    } catch (\TradersPost\Exception\ConfigurationException $e) {
                        $this->assertStringContainsString('holds no certificate', $e->getMessage());
                    }
                }
            }

            foreach (['CERTIFICATE', 'TRUSTED CERTIFICATE', 'X509 CERTIFICATE'] as $label) {
                file_put_contents($file, "# a comment\n-----BEGIN $label-----\n");
                $this->assertNotNull(new Client('token', caFile: $file));
            }
        } finally {
            unlink($file);
        }
    }

    public function testACaFileThatCannotBeReadIsRefusedWhenTheClientIsBuiltAndAnEmptyOneIsUnset(): void
    {
        new Client('token', caFile: '');
        new OAuth(caFile: '');

        foreach ([static fn () => new Client('token', caFile: '/no/such/ca.pem'), static fn () => new OAuth(caFile: '/no/such/ca.pem')] as $build) {
            try {
                $build();
                $this->fail('a CA file that is not there is a mistake of the configuration');
            } catch (ConfigurationException $e) {
                $this->assertStringContainsString('caFile', $e->getMessage());
            }
        }
    }

    /** Starts the one-request HTTPS server and answers its port. */
    private function httpsServer(int $unused): int
    {
        $this->process = proc_open([PHP_BINARY, __DIR__ . '/Support/tls-server.php', $this->ca->serverCertFile, $this->ca->serverKeyFile, self::ACCOUNT], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($this->process);

        return (int) trim((string) fgets($pipes[1]));
    }
}
