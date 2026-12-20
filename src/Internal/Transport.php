<?php

declare(strict_types=1);

namespace TradersPost\Internal;

use Closure;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface as HttpClient;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;
use TradersPost\Exception\ConnectionException;
use TradersPost\Exception\TradersPostException;

/**
 * What the generated API classes send their requests through: it adds an `Idempotency-Key` to every write, retries what is safe to
 * retry, and turns every answer that is not a success into the exceptions of `TradersPost\Exception`.
 *
 * Up to `$maxRetries` retries, after the time the API asked for (`Retry-After`, at most 30 s) or an exponential, jittered pause,
 * always under the same key. A read is retried after a 429, 502, 503, 504 or any failure without an answer. A write is retried only
 * when it cannot have been applied: after a 429, after a 503 that carries `Retry-After` and whose outcome is not unknown
 * (`outcome_unknown`, `Idempotency-Key-Kept`), or after a connection failure before the request was sent (refused, DNS, TLS). Never
 * after a bare 502, a 503 without `Retry-After`, a 504 or a timeout while waiting for the answer: a missed order beats a duplicate. A write
 * that sends an order or closes positions at a broker (create or modify an order, close, close all) is retried only after a 429 or a
 * failure before the request was sent, never after any 5xx.
 *
 * @internal
 */
final class Transport implements ClientInterface
{
    private const WRITE_FREE = ['GET', 'HEAD', 'OPTIONS'];

    /**
     * @param Closure(float): void|null                              $sleeper    waits that many seconds; `usleep` by default
     * @param Closure(ResponseInterface, RequestInterface): void|null $onResponse sees every answer received, a success or not
     */
    public function __construct(
        private readonly HttpClient $http,
        private readonly int $maxRetries,
        private readonly ?Closure $sleeper = null,
        private readonly ?Closure $onResponse = null,
    ) {
    }

    /** @param array<string, mixed> $options */
    public function send(RequestInterface $request, array $options = []): ResponseInterface
    {
        $write  = ! in_array(strtoupper($request->getMethod()), self::WRITE_FREE, true);
        $broker = self::brokerWrite($request);

        if ($write && ! $request->hasHeader('Idempotency-Key')) {
            $request = $request->withHeader('Idempotency-Key', self::uuid());
        }

        for ($attempt = 0;; $attempt++) {
            if ($request->getBody()->isSeekable()) {
                $request->getBody()->rewind();
            }

            try {
                $response = $this->http->sendRequest($request);
            } catch (ClientExceptionInterface $e) {
                if ($attempt >= $this->maxRetries || ($write && ! self::notSent($e))) {
                    throw new ConnectionException('Could not get an answer from the TradersPost API: ' . $e->getMessage(), retryable: ! $write || self::notSent($e), previous: $e);
                }

                $this->pause(self::backoff($attempt));

                continue;
            }

            if ($this->onResponse !== null) {
                ($this->onResponse)($response, $request);
            }

            if ($response->getStatusCode() < 300) {
                return $response;
            }

            if ($attempt >= $this->maxRetries || ! TradersPostException::answerAllowsRetry($request->getMethod(), $response, $broker)) {
                throw TradersPostException::fromResponse($response, $request->getMethod(), $broker);
            }

            $this->pause(self::delay($response, $attempt));
        }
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
     * Whether the call sends an order or closes positions at a broker: create or modify an order, close or close all positions. Such a
     * call is retried only after a 429 or a failure before it was sent; a 503 that carries `Retry-After` does not make it safe.
     */
    private static function brokerWrite(RequestInterface $request): bool
    {
        $path = $request->getUri()->getPath();

        return match (strtoupper($request->getMethod())) {
            'POST' => preg_match('~/v1/connection-accounts/[^/]+/orders$~', $path) === 1,
            'PATCH' => preg_match('~/v1/connection-accounts/[^/]+/orders/[^/]+$~', $path) === 1,
            'DELETE' => preg_match('~/v1/connection-accounts/[^/]+/positions(/[^/]+)?$~', $path) === 1,
            default => false,
        };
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

    /** Seconds: what `Retry-After` asks for (at most 30), else the backoff. */
    private static function delay(ResponseInterface $response, int $attempt): float
    {
        $header = $response->getHeaderLine('Retry-After');

        if ($header === '') {
            return self::backoff($attempt);
        }

        $seconds = ctype_digit($header) ? (int) $header : (strtotime($header) === false ? null : max(0, strtotime($header) - time()));

        return $seconds === null ? self::backoff($attempt) : (float) min($seconds, 30);
    }

    /** Seconds: 0.5, 1, 2, 4, 8 at most, each between its half and its whole. */
    private static function backoff(int $attempt): float
    {
        return min(0.5 * 2 ** $attempt, 8.0) * (0.5 + mt_rand() / mt_getrandmax() / 2);
    }

    private function pause(float $seconds): void
    {
        if ($this->sleeper !== null) {
            ($this->sleeper)($seconds);

            return;
        }

        usleep((int) ($seconds * 1_000_000));
    }
}
