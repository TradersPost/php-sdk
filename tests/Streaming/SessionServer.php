<?php

declare(strict_types=1);

namespace TradersPost\Tests\Streaming;

use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use Psr\Log\NullLogger;

use function Amp\delay;

/**
 * `POST /v1/streaming/sessions` on the loopback interface, for the test of the session call: it records each request and answers from a
 * script, after a delay.
 */
final class SessionServer
{
    /** @var list<array{headers: array<string, string>, body: string, at: float, answered: float}> */
    public array $requests = [];

    public int $port = 0;

    /** Serve https:// with this certificate instead of http://. */
    public ?\Amp\Socket\Certificate $certificate = null;

    /** @var list<int> statuses to answer first, one per request (then 201) */
    public array $statuses = [];

    /** @var array<int, array<string, string>> extra headers of those answers, by request index */
    public array $headers = [];

    /** @var array<int, float> seconds to wait before answering, by request index */
    public array $delays = [];

    private SocketHttpServer $server;

    public function __construct(private readonly string $streamUrl)
    {
    }

    public function start(): void
    {
        $this->server = SocketHttpServer::createForDirectAccess(new NullLogger());
        $this->server->expose(new \Amp\Socket\InternetAddress('127.0.0.1', 0), $this->certificate === null ? null : (new \Amp\Socket\BindContext())->withTlsContext((new \Amp\Socket\ServerTlsContext())->withDefaultCertificate($this->certificate)));
        $this->server->start(new ClosureRequestHandler($this->handle(...)), new DefaultErrorHandler());
        $this->port = $this->server->getServers()[0]->getAddress()->getPort();
    }

    public function stop(): void
    {
        $this->server->stop();
    }

    public function baseUrl(): string
    {
        return ($this->certificate === null ? 'http' : 'https') . '://127.0.0.1:' . $this->port;
    }

    private function handle(Request $request): Response
    {
        $index = count($this->requests);
        $headers = [];

        foreach (['authorization', 'user-agent', 'idempotency-key', 'content-type', 'accept'] as $name) {
            $headers[$name] = $request->getHeader($name) ?? '';
        }

        $this->requests[$index] = ['headers' => $headers, 'body' => $request->getBody()->buffer(), 'at' => microtime(true), 'answered' => 0.0];
        $request->getUri()->getPath() === '/v1/streaming/sessions' && $request->getMethod() === 'POST' || throw new \LogicException('unexpected request');

        delay($this->delays[$index] ?? 0.0);
        $this->requests[$index]['answered'] = microtime(true);
        $status = $this->statuses[$index] ?? 201;

        if ($status !== 201) {
            return new Response($status, ['content-type' => 'application/problem+json'] + ($this->headers[$index] ?? []), json_encode(['title' => 'No', 'status' => $status, 'code' => 'nope'], JSON_THROW_ON_ERROR));
        }

        return new Response(201, ['content-type' => 'application/json'], json_encode([
            'subprotocol' => 'traderspost.v1',
            'endpoints' => ['market' => ['url' => $this->streamUrl, 'ticket' => 'ok-' . ($index + 1), 'expires_at' => '2026-01-02T15:05:05Z']],
            'accounts' => [],
            'limits' => ['max_connections' => 2, 'max_subscriptions' => 25, 'max_symbols' => 100, 'max_message_bytes' => 16384],
        ], JSON_THROW_ON_ERROR));
    }
}
