<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\HttpException;
use Amp\Http\Client\Request;
use Amp\Http\Client\SocketException;
use Amp\Http\Client\TlsException;
use GuzzleHttp\Psr7\Response;
use TradersPost\Exception\ApiErrorException;
use TradersPost\Exception\ConnectionException;
use TradersPost\Exception\TradersPostException;
use TradersPost\Internal\Transport;
use TradersPost\Model\StreamingSession;
use TradersPost\ObjectSerializer;

/**
 * `POST /v1/streaming/sessions` on the event loop: a stream opens a session for every connection and every renewal, and the blocking
 * Guzzle call would stop the pings, the silence watchdog and the other endpoint while it waits.
 *
 * It sends what the client sends (token, User-Agent, base URL) and one `Idempotency-Key`, once: it does not retry, the stream's own back-off
 * opens the next session. A failed call raises the same `TradersPostException` subclasses as the client. The token is sent as a header
 * and is in no message.
 *
 * For a proxy, a private CA or other TLS settings, pass an `Amp\Http\Client\HttpClient` built for them.
 */
final class SessionOpener
{
    private ?HttpClient $http;

    public function __construct(private readonly SessionSettings $settings, ?HttpClient $http = null)
    {
        Dependencies::require(HttpClientBuilder::class, 'amphp/http-client');

        $this->http = $http;
    }

    /**
     * @throws TradersPostException
     * @throws \Amp\CancelledException
     */
    public function open(?Cancellation $cancellation = null): StreamingSession
    {
        $this->http ??= $this->settings->caFile === null ? HttpClientBuilder::buildDefault() : AmpTls::trusting($this->settings->caFile);
        $token = $this->settings->tokens->token();
        $key = Transport::uuid();

        $request = new Request(rtrim($this->settings->baseUrl, '/') . '/v1/streaming/sessions', 'POST');
        $request->setHeader('Authorization', 'Bearer ' . $token);
        $request->setHeader('User-Agent', $this->settings->userAgent);
        $request->setHeader('Accept', 'application/json');
        $request->setHeader('Content-Type', 'application/json');
        $request->setHeader('Idempotency-Key', $key);
        $request->setBody('{}');
        $request->setTransferTimeout(30);

        try {
            $answer = $this->http->request($request, $cancellation);
            $body = $answer->getBody()->buffer($cancellation, 1_048_576);
        } catch (HttpException $e) {
            $notSent = ($e instanceof SocketException && $e->getPrevious() instanceof \Amp\Socket\ConnectException) || $e instanceof TlsException;

            throw new ConnectionException('Could not get an answer from the TradersPost API: ' . $e::class, retryable: $notSent, outcomeUnknown: !$notSent, idempotencyKey: $key, previous: $e);
        }

        $response = new Response($answer->getStatus(), $answer->getHeaders(), $body);

        if ($response->getStatusCode() < 300) {
            $session = ObjectSerializer::deserialize(json_decode($body), StreamingSession::class);

            if (!$session instanceof StreamingSession) {
                throw new ApiErrorException('The answer of the API could not be read.', $response->getStatusCode());
            }

            return $session;
        }

        throw ApiErrorException::fromResponse($response, 'POST', false, $key);
    }
}
