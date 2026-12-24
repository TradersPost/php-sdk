<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpException;
use Amp\Socket\ConnectContext;
use Amp\Websocket\Client\Rfc6455ConnectionFactory;
use Amp\Websocket\Client\Rfc6455Connector;
use Amp\Websocket\Client\WebsocketConnectException;
use Amp\Websocket\Client\WebsocketConnector;
use Amp\Websocket\Client\WebsocketHandshake;
use Amp\Websocket\Parser\Rfc6455ParserFactory;
use TradersPost\Exception\ApiErrorException;
use TradersPost\Exception\TransportError;

use function Amp\async;

/**
 * The default connector, on amphp/websocket-client (a Composer `suggest`: `composer require amphp/websocket-client`).
 *
 * The library has no subprotocol option, so the subprotocol goes in the `Sec-WebSocket-Protocol` header. TLS verifies the peer against the
 * system CA bundle; for a private CA or a proxy, give it an `Amp\Http\Client\HttpClient` built for it (`Stream::open()` does that with its
 * `httpClient` argument), or your own `Amp\Websocket\Client\WebsocketConnector` as `$inner`.
 */
final class AmpConnector implements Connector
{
    /** How long a close waits for the gateway's answer before the socket is dropped, in seconds. */
    private const CLOSE_WAIT = 1;

    private readonly WebsocketConnector $inner;

    /**
     * @param int             $messageSizeLimit largest message accepted, in bytes (the server's limit is 1 MiB)
     * @param HttpClient|null $httpClient       the client that makes the upgrade request: its TLS context (a private CA) and proxy settings apply to the socket; ignored when `$inner` is given
     */
    public function __construct(?WebsocketConnector $inner = null, int $messageSizeLimit = 1_048_576, ?HttpClient $httpClient = null)
    {
        Dependencies::require();

        $this->inner = $inner ?? new Rfc6455Connector(new Rfc6455ConnectionFactory(parserFactory: new Rfc6455ParserFactory(messageSizeLimit: $messageSizeLimit), closePeriod: self::CLOSE_WAIT), $httpClient ?? OneAttemptConnector::client((new ConnectContext())->withTcpNoDelay()));
    }

    public function connect(#[\SensitiveParameter] string $url, #[\SensitiveParameter] string $ticket, string $subprotocol, ?Cancellation $cancellation = null): Connection
    {
        $handshake = (new WebsocketHandshake($url))
            ->withHeader('Authorization', 'Bearer ' . $ticket)
            ->withHeader('Sec-WebSocket-Protocol', $subprotocol);

        // In a fiber of its own, which answers only what the errors below need: PHP records in every trace what a fiber was resumed with,
        // and the library's response and exceptions hold the request, whose header holds the ticket.
        $inner = $this->inner;
        $answer = async(static function () use ($inner, $handshake, $cancellation, $ticket): AmpConnection|array {
            try {
                return new AmpConnection($inner->connect($handshake, $cancellation));
            } catch (\Amp\CancelledException $e) {
                \TradersPost\Internal\Traces::withoutArguments($e);

                throw $e;
            } catch (WebsocketConnectException $e) {
                $retry = ApiErrorException::retryAfterOf($e->getResponse()->getHeader('retry-after') ?? '');

                return ['status' => $e->getResponse()->getStatus(), 'retryAfter' => $retry === null ? null : (int) ceil($retry)];
            } catch (HttpException $e) {
                return ['class' => $e::class, 'message' => str_replace($ticket, '***', $e->getMessage())];
            }
        })->await();

        if ($answer instanceof AmpConnection) {
            return $answer;
        }

        // nothing of the library's exception is chained: its response holds the request
        if (isset($answer['status'])) {
            throw new HandshakeFailed($answer['status'], $answer['retryAfter']);
        }

        // its words are kept for diagnosis, in an exception of our own
        throw new ConnectFailed('The stream could not connect: ' . $answer['class'], new TransportError($answer['class'], $answer['message']));
    }
}
