<?php

declare(strict_types=1);

namespace TradersPost\Tests\Streaming;

use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use Amp\Websocket\Server\Rfc6455Acceptor;
use Amp\Websocket\Server\Websocket;
use Amp\Websocket\Server\WebsocketAcceptor;
use Amp\Websocket\Server\WebsocketClientHandler;
use Amp\Websocket\WebsocketClient;
use Psr\Log\NullLogger;

/**
 * A TradersPost gateway on a real local socket (plain ws://), for the one test of the real WebSocket transport. The ticket decides what
 * it does: `ok-*` serves, `revoked-*` closes with 4403 after the subscribe, `refused-*` answers the upgrade with 401, `busy-*` with 503
 * and `Retry-After: 2`.
 */
final class AmpGateway implements WebsocketClientHandler, WebsocketAcceptor
{
    /** @var list<array{ticket: string, subprotocol: ?string, commands: list<array<string, mixed>>, times: list<float>}> */
    public array $connections = [];

    public int $port = 0;

    /** Serve wss:// with this certificate instead of ws://. */
    public ?\Amp\Socket\Certificate $certificate = null;

    private SocketHttpServer $server;

    private Rfc6455Acceptor $inner;

    public function start(): void
    {
        $this->inner = new Rfc6455Acceptor();
        $this->server = SocketHttpServer::createForDirectAccess(new NullLogger());
        $this->server->expose(new \Amp\Socket\InternetAddress('127.0.0.1', 0), $this->certificate === null ? null : (new \Amp\Socket\BindContext())->withTlsContext((new \Amp\Socket\ServerTlsContext())->withDefaultCertificate($this->certificate)));
        $this->server->start(new Websocket($this->server, new NullLogger(), $this, $this), new DefaultErrorHandler());
        $this->port = $this->server->getServers()[0]->getAddress()->getPort();
    }

    public function stop(): void
    {
        $this->server->stop();
    }

    public function url(string $endpoint = 'market'): string
    {
        return ($this->certificate === null ? 'ws' : 'wss') . "://127.0.0.1:{$this->port}/stream/{$endpoint}";
    }

    public function handleHandshake(Request $request): Response
    {
        $auth = $request->getHeader('authorization') ?? '';
        $ticket = str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : '';

        if ($ticket === '' || str_starts_with($ticket, 'refused')) {
            return new Response(401, ['content-type' => 'application/problem+json'], '{"code":"invalid_ticket"}');
        }

        if (str_starts_with($ticket, 'dated')) {
            return new Response(503, ['retry-after' => gmdate('D, d M Y H:i:s', time() + 120) . ' GMT']);
        }

        if (str_starts_with($ticket, 'busy')) {
            return new Response(503, ['retry-after' => '2', 'content-type' => 'application/problem+json'], '{"code":"streaming_busy"}');
        }

        $response = $this->inner->handleHandshake($request);

        if ($response->getStatus() === 101) {
            $offered = array_map('trim', explode(',', $request->getHeader('sec-websocket-protocol') ?? ''));

            if (in_array('traderspost.v1', $offered, true)) {
                $response->setHeader('sec-websocket-protocol', 'traderspost.v1');
            }
        }

        return $response;
    }

    public function handleClient(WebsocketClient $client, Request $request, Response $response): void
    {
        $ticket = substr($request->getHeader('authorization') ?? '', 7);
        $index = count($this->connections);
        $this->connections[$index] = ['ticket' => $ticket, 'subprotocol' => $request->getHeader('sec-websocket-protocol'), 'commands' => [], 'times' => []];
        $send = static fn (array $m) => $client->sendText(json_encode($m + ['ts' => gmdate('Y-m-d\TH:i:s\Z')], JSON_THROW_ON_ERROR));

        $send(['type' => 'hello', 'protocol' => 'traderspost.stream.v1', 'session_id' => 'ses_local', 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 900), 'heartbeat_interval_ms' => 25000, 'limits' => [], 'accounts' => [], 'sources' => []]);

        while (($message = $client->receive()) !== null) {
            $command = json_decode($message->buffer(), true);

            if (!is_array($command)) {
                $client->close(4400, 'protocol');

                return;
            }

            /** @var array<string, mixed> $command */
            $this->connections[$index]['commands'][] = $command;
            $this->connections[$index]['times'][] = microtime(true);

            switch ($command['op'] ?? '') {
                case 'subscribe':
                    $send(['type' => 'subscribed', 'id' => $command['id'], 'subscription_id' => 'sub_1', 'channels' => ['quotes'], 'accounts' => []]);

                    if (str_starts_with($ticket, 'revoked')) {
                        $client->close(4403, 'access removed');

                        return;
                    }

                    $send(['type' => 'quote', 'subscriptions' => ['sub_1'], 'source' => ['connection_account_id' => 'acc'], 'data' => ['symbol' => 'AAPL', 'bid' => '190.10', 'ask' => '190.12', 'last' => '190.1100', 'mark' => null]]);

                    break;
                case 'ping':
                    $send(['type' => 'pong', 'id' => $command['id'] ?? null]);

                    break;
            }
        }
    }
}
