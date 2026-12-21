<?php

declare(strict_types=1);

namespace TradersPost\Internal;

use Closure;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\ClientInterface as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface as HttpClient;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;
use TradersPost\Exception\ApiErrorException;
use TradersPost\Exception\ConnectionException;
use TradersPost\Exception\InvalidArgumentException;
use TradersPost\Exception\TimeoutException;

/**
 * What the generated API classes send their requests through: it adds an `Idempotency-Key` to every write, sends the request once, and
 * turns every answer that is not a success, and every failure without an answer, into the exceptions of `TradersPost\Exception`.
 *
 * It never retries and never waits: the caller decides what to do with a failure, and the exception carries what that takes (the
 * status, all headers, the body, `retryAfter` and the idempotency key that was sent).
 *
 * @internal
 */
final class Transport implements ClientInterface
{
    private const WRITE_FREE = ['GET', 'HEAD', 'OPTIONS'];

    /** @param Closure(ResponseInterface, RequestInterface): void|null $onResponse sees every answer received, a success or not */
    public function __construct(
        private readonly HttpClient $http,
        private readonly ?Closure $onResponse = null,
    ) {
    }

    /** @param array<string, mixed> $options */
    public function send(RequestInterface $request, array $options = []): ResponseInterface
    {
        $write   = ! in_array(strtoupper($request->getMethod()), self::WRITE_FREE, true);
        $broker  = self::brokerWrite($request);
        $preview = self::isPreview($request);

        $call = Guard::take();

        foreach ($call?->headers ?? [] as $name => $value) {
            $request = $request->withHeader((string) $name, $value);
        }

        if ($call?->idempotencyKey !== null) {
            if (! $write || $preview) {
                throw new InvalidArgumentException('An idempotency key is for a write: this call is ' . ($write ? 'a preview, which changes nothing.' : 'a read.'));
            }

            $request = $request->withHeader('Idempotency-Key', $call->idempotencyKey);
        } elseif ($write && ! $preview && ! $request->hasHeader('Idempotency-Key')) {
            $request = $request->withHeader('Idempotency-Key', self::uuid());
        }

        $key = $request->getHeaderLine('Idempotency-Key');
        $key = $key === '' ? null : $key;

        if ($request->getBody()->isSeekable()) {
            $request->getBody()->rewind();
        }

        try {
            // a call's own timeout reaches Guzzle as its `timeout` (the whole request) and `connect_timeout`; another PSR-18 client keeps its own
            $response = $call?->timeout !== null && $this->http instanceof GuzzleClient
                ? $this->http->send($request, ['timeout' => $call->timeout, 'connect_timeout' => min($call->timeout, 10.0), 'http_errors' => false])
                : $this->http->sendRequest($request);
        } catch (ClientExceptionInterface $e) {
            $notSent = self::notSent($e);
            $message = 'Could not get an answer from the TradersPost API: ' . $e->getMessage();
            // a read is safe to repeat; a write only when the request never left, otherwise it may have been applied
            $arguments = ['previous' => $e, 'retryable' => ! $write || $notSent, 'outcomeUnknown' => $write && ! $notSent, 'idempotencyKey' => $key];

            throw self::timedOut($e) ? new TimeoutException($message, ...$arguments) : new ConnectionException($message, ...$arguments);
        }

        if ($this->onResponse !== null) {
            ($this->onResponse)($response, $request);
        }

        if ($call?->onResponse !== null) {
            ($call->onResponse)($response, $request);
        }

        if ($response->getStatusCode() < 300) {
            return $response;
        }

        throw ApiErrorException::fromResponse($response, $request->getMethod(), $broker, $key);
    }

    /** @param array<string, mixed> $options */
    public function sendAsync(RequestInterface $request, array $options = []): PromiseInterface
    {
        try {
            return Create::promiseFor($this->send($request, $options));
        } catch (Throwable $e) {
            return Create::rejectionFor($e);
        }
    }

    /** @param array<string, mixed> $options */
    public function request(string $method, $uri, array $options = []): ResponseInterface
    {
        return $this->send($this->build($method, $uri, $options), $options);
    }

    /** @param array<string, mixed> $options */
    public function requestAsync(string $method, $uri, array $options = []): PromiseInterface
    {
        return $this->sendAsync($this->build($method, $uri, $options), $options);
    }

    /**
     * @param string|\Psr\Http\Message\UriInterface $uri
     * @param array<string, mixed>                    $options
     */
    private function build(string $method, $uri, array $options): RequestInterface
    {
        /** @var array<string, string|list<string>> $headers */
        $headers = $options['headers'] ?? [];
        /** @var \Psr\Http\Message\StreamInterface|string|null $body */
        $body = $options['body'] ?? null;

        return new Request($method, $uri, $headers, $body);
    }

    public function getConfig(?string $option = null)
    {
        return $option === null ? [] : null;
    }

    /** A random version 4 UUID. */
    public static function uuid(): string
    {
        $bytes    = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * Whether the call sends an order or closes positions at a broker: create, modify or cancel an order, cancel all orders, close or
     * close all positions. Such a call is advised as repeatable only after a 429 or a failure before it was sent; a 503 that carries
     * `Retry-After` does not make it safe, and any 5xx or a 408 leaves its outcome unknown.
     */
    private static function brokerWrite(RequestInterface $request): bool
    {
        $path = $request->getUri()->getPath();

        return match (strtoupper($request->getMethod())) {
            'POST' => preg_match('~/v1/connection-accounts/[^/]+/orders$~', $path) === 1,
            'PATCH' => preg_match('~/v1/connection-accounts/[^/]+/orders/[^/]+$~', $path) === 1,
            'DELETE' => preg_match('~/v1/connection-accounts/[^/]+/(orders|positions)(/[^/]+)?$~', $path) === 1,
            default => false,
        };
    }

    /** Whether the call is a dry run (`dry_run=true`): it changes nothing, so it has no idempotency key. */
    private static function isPreview(RequestInterface $request): bool
    {
        parse_str($request->getUri()->getQuery(), $query);

        return in_array($query['dry_run'] ?? null, ['true', '1'], true);
    }

    /** Whether the failure is a deadline that passed: a curl timeout (error 28) or a client that says it timed out. */
    private static function timedOut(ClientExceptionInterface $e): bool
    {
        $errno = $e instanceof ConnectException ? ($e->getHandlerContext()['errno'] ?? 0) : 0;

        return $errno === 28 || stripos($e->getMessage(), 'timed out') !== false || stripos($e->getMessage(), 'timeout') !== false;
    }

    /** Whether the failure happened before the request was written: refused, unresolved host, failed TLS handshake or connect timeout. */
    private static function notSent(ClientExceptionInterface $e): bool
    {
        if (! $e instanceof ConnectException) {
            return false;
        }

        $errno = $e->getHandlerContext()['errno'] ?? 0;

        return in_array($errno, [6, 7, 35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 83, 90], true)
            || ($errno === 28 && stripos($e->getMessage(), 'Connection timed out') !== false);
    }
}
