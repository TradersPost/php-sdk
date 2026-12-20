<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use Amp\Cancellation;
use Amp\Http\Client\HttpException;
use Amp\Websocket\Client\Rfc6455ConnectionFactory;
use Amp\Websocket\Client\Rfc6455Connector;
use Amp\Websocket\Client\WebsocketConnectException;
use Amp\Websocket\Client\WebsocketConnector;
use Amp\Websocket\Client\WebsocketHandshake;
use Amp\Websocket\Parser\Rfc6455ParserFactory;

/**
 * The default connector, on amphp/websocket-client (a Composer `suggest`: `composer require amphp/websocket-client`).
 *
 * The library has no subprotocol option, so the subprotocol goes in the `Sec-WebSocket-Protocol` header. TLS verifies the peer against the
 * system CA bundle; for a private CA or another proxy, build your own `Amp\Websocket\Client\WebsocketConnector` (an `Rfc6455Connector`
 * with your `HttpClient`) and pass it here.
 */
final class AmpConnector implements Connector
{
    private readonly WebsocketConnector $inner;

    /** @param int $messageSizeLimit largest message accepted, in bytes (the server's limit is 1 MiB) */
    public function __construct(?WebsocketConnector $inner = null, int $messageSizeLimit = 1_048_576)
    {
        Dependencies::require();

        $this->inner = $inner ?? new Rfc6455Connector(new Rfc6455ConnectionFactory(parserFactory: new Rfc6455ParserFactory(messageSizeLimit: $messageSizeLimit)));
    }

    public function connect(string $url, string $ticket, string $subprotocol, ?Cancellation $cancellation = null): Connection
    {
        $handshake = (new WebsocketHandshake($url))
            ->withHeader('Authorization', 'Bearer ' . $ticket)
            ->withHeader('Sec-WebSocket-Protocol', $subprotocol);

        try {
            return new AmpConnection($this->inner->connect($handshake, $cancellation));
        } catch (WebsocketConnectException $e) {
            $retry = $e->getResponse()->getHeader('retry-after');

            throw new HandshakeFailed($e->getResponse()->getStatus(), $retry !== null && ctype_digit($retry) ? (int) $retry : null, $e);
        } catch (HttpException $e) {
            throw new ConnectFailed('The stream could not connect: ' . $e::class, $e);
        }
    }
}
