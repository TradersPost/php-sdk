<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use Amp\ByteStream\BufferException;
use Amp\ByteStream\StreamException;
use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\HttpException;
use Amp\Http\Client\Request;
use Amp\Http\Client\SocketException;
use Amp\Http\Client\TlsException;
use GuzzleHttp\Psr7\Response;
use Throwable;
use TradersPost\Exception\ApiErrorException;
use TradersPost\Exception\ConnectionException;
use TradersPost\Exception\TradersPostException;
use TradersPost\Exception\TransportError;
use TradersPost\Internal\Hidden;
use TradersPost\Internal\Traces;
use TradersPost\Internal\Transport;
use TradersPost\Model\StreamingSession;
use TradersPost\ObjectSerializer;

use function Amp\async;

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

    /** Only the default client's errors can prove the call was not sent: a given one may retry and report its last attempt alone. */
    private readonly bool $ownClient;

    public function __construct(private readonly SessionSettings $settings, ?HttpClient $http = null)
    {
        Dependencies::require(HttpClientBuilder::class, 'amphp/http-client');

        $this->http = $http;
        $this->ownClient = $http === null;
    }

    /**
     * @throws TradersPostException
     * @throws \Amp\CancelledException
     */
    public function open(?Cancellation $cancellation = null): StreamingSession
    {
        // the default client follows no redirect and retries nothing: the call holds the token, and one call is one request
        $this->http ??= $this->settings->caFile === null ? OneAttemptConnector::client() : AmpTls::trusting($this->settings->caFile);
        $token = $this->settings->tokens->token();
        // a provider that waited past a `stop()` opens nothing: its token came for a stream that has ended
        $cancellation?->throwIfRequested();
        $key = Transport::uuid();

        $request = new Request(rtrim($this->settings->baseUrl, '/') . '/v1/streaming/sessions', 'POST');
        $request->setHeader('Authorization', 'Bearer ' . $token);
        $request->setHeader('User-Agent', $this->settings->userAgent);
        $request->setHeader('Accept', 'application/json');
        $request->setHeader('Content-Type', 'application/json');
        $request->setHeader('Idempotency-Key', $key);
        $request->setBody('{}');
        $request->setTransferTimeout(30);

        // The request runs in a fiber of its own, which answers plain values and a sealed body: PHP records in every trace what a fiber was
        // resumed with, and Amp's response and exceptions hold the request, whose header holds the token.
        $http = $this->http;
        $ownClient = $this->ownClient;
        $answer = async(static function () use ($http, $ownClient, $request, $cancellation, $token): array {
            $failed = static fn (Throwable $e): array => [
                'class' => $e::class,
                'message' => preg_replace('#(://)[^/@\s]*@#', '$1', str_replace($token, '***', $e->getMessage())) ?? '',
                'notSent' => $ownClient && (($e instanceof SocketException && $e->getPrevious() instanceof \Amp\Socket\ConnectException) || $e instanceof TlsException),
            ];

            try {
                $response = $http->request($request, $cancellation);

                return ['status' => $response->getStatus(), 'headers' => $response->getHeaders(), 'body' => Hidden::of($response->getBody()->buffer($cancellation, 1_048_576))];
            } catch (\Amp\CancelledException $e) {
                Traces::withoutArguments($e);

                throw $e;
            } catch (BufferException | StreamException $e) {
                return ['cut' => true] + $failed($e);
            } catch (\Exception $e) {
                // HttpException, or what a given client raises of its own, whose trace would hold the request
                return ['cut' => false] + $failed($e);
            }
        })->await();

        if (isset($answer['class'])) {
            $cause = new TransportError($answer['class'], $answer['message']);

            // the answer broke off or is too large: the session may have been opened
            if ($answer['cut']) {
                throw new ConnectionException('Could not read the answer of the TradersPost API: ' . $answer['class'], outcomeUnknown: true, idempotencyKey: $key, previous: $cause);
            }

            throw new ConnectionException('Could not get a whole answer from the TradersPost API: ' . $answer['class'], retryable: $answer['notSent'], outcomeUnknown: !$answer['notSent'], idempotencyKey: $key, previous: $cause);
        }

        $body = $answer['body']->reveal();
        $response = new Response($answer['status'], $answer['headers'], $body);

        if ($response->getStatusCode() < 300) {
            $data = json_decode($body);

            try {
                $session = is_object($data) ? ObjectSerializer::deserialize($data, StreamingSession::class) : null;
            } catch (Throwable) {
                $session = null;
            }

            if (!$session instanceof StreamingSession) {
                $id = $response->getHeaderLine('X-Request-Id');

                // what the parser said is not chained: it may quote the ticket
                throw new ApiErrorException('The answer of the API could not be read.' . Transport::LEFT_OUT, $response->getStatusCode(), requestId: $id === '' ? null : $id, headers: $response->getHeaders(), idempotencyKey: $key, outcomeUnknown: true);
            }

            return $session;
        }

        throw ApiErrorException::fromResponse($response, 'POST', false, $key);
    }
}
