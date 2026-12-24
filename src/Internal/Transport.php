<?php

declare(strict_types=1);

namespace TradersPost\Internal;

use Amp\CancelledException;
use Closure;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\ClientInterface as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface as HttpClient;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;
use TradersPost\Exception\ApiErrorException;
use TradersPost\Exception\ConnectionException;
use TradersPost\Exception\InvalidArgumentException;
use TradersPost\Exception\TimeoutException;
use TradersPost\Exception\TransportError;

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
    /** What the message of an error says when the body of a success is not on it. */
    public const LEFT_OUT = ' The body was left out: it may hold a secret.';

    private const WRITE_FREE = ['GET', 'HEAD', 'OPTIONS'];

    /** The most a streaming session answer may hold: a real one is small. */
    private const MAX_SESSION_ANSWER = 1_048_576;

    /**
     * @param Closure(ResponseInterface, RequestInterface): void|null $onResponse sees every answer received, a success or not
     * @param bool $ownClient whether `$http` is the SDK's default client, which sends a call once. Only its errors can prove that a write
     *                        was not sent: a given client may retry (Guzzle's `Middleware::retry`) and report its last attempt alone.
     */
    public function __construct(
        private readonly HttpClient $http,
        private readonly ?Closure $onResponse = null,
        private readonly ?TokenSource $tokens = null,
        private bool $ownClient = false,
    ) {
    }

    /** @return array<string, string> the given client may hold a proxy password, so a dump names its class alone */
    public function __debugInfo(): array
    {
        return ['http' => $this->http::class];
    }

    /** @param array<string, mixed> $options */
    public function send(#[\SensitiveParameter] RequestInterface $request, array $options = []): ResponseInterface
    {
        $write   = ! in_array(strtoupper($request->getMethod()), self::WRITE_FREE, true);
        $broker  = self::brokerWrite($request);
        $preview = self::isPreview($request);
        $secret  = self::answersSecret($request);

        $state = Guard::take();
        $call  = $state?->options;

        self::requireIds($request);

        // the request with the token is another variable: a trace shows what a parameter holds when the exception is made
        $sent = $request;
        self::requireSendable(($call?->headers ?? []) + ['Idempotency-Key' => $call?->idempotencyKey ?? '']);

        foreach ($call?->headers ?? [] as $name => $value) {
            $sent = $sent->withHeader((string) $name, $value);
        }

        if ($call?->idempotencyKey !== null) {
            if (! $write || $preview) {
                throw new InvalidArgumentException('An idempotency key is for a write: this call is ' . ($write ? 'a preview, which changes nothing.' : 'a read.'));
            }

            $sent = $sent->withHeader('Idempotency-Key', $call->idempotencyKey);
        } elseif ($write && ! $preview && trim($sent->getHeaderLine('Idempotency-Key')) === '') {
            // an empty key of the caller is replaced, never sent empty
            $sent = $sent->withHeader('Idempotency-Key', self::uuid());
        }

        // the key a method was given is in the request by now
        self::requireSendable(['Idempotency-Key' => $sent->getHeader('Idempotency-Key')]);

        $key = $sent->getHeaderLine('Idempotency-Key');
        $key = $key === '' ? null : $key;

        // asked once for this request, before anything is sent: a failure is not an unknown outcome
        if ($this->tokens !== null) {
            $sent = $sent->withHeader('Authorization', 'Bearer ' . $this->tokens->token());
        }

        if ($broker) {
            $sent = self::withoutNulls($sent);
        }

        if ($sent->getBody()->isSeekable()) {
            $sent->getBody()->rewind();
        }

        $limit    = str_ends_with($sent->getUri()->getPath(), '/v1/streaming/sessions') ? self::MAX_SESSION_ANSWER : null;
        $response = null;
        $unread   = false;

        try {
            // a call's own timeout reaches Guzzle as its `timeout` (the whole request) and `connect_timeout`; another PSR-18 client keeps its own.
            // No redirect is followed, as `sendRequest()` follows none: a call is sent once.
            $response = $call?->timeout !== null && $this->http instanceof GuzzleClient
                ? $this->http->send($sent, ['timeout' => $call->timeout, 'connect_timeout' => min($call->timeout, 10.0), 'http_errors' => false, 'allow_redirects' => false])
                : $this->http->sendRequest($sent);
            // The body is read here, once: with a client that reads it later (amphp) it can still be cut, and other calls can run meanwhile.
            $body = self::bodyOf($response, $limit);
        } catch (CancelledException $e) {
            Traces::withoutArguments($e); // raised inside the client, whose frames hold the request

            if (! $write || $preview) {
                throw $e;
            }

            // the request may be on the wire: a write that is applied has no known outcome
            throw new ConnectionException('The call was cancelled before the whole answer of the TradersPost API arrived.', previous: $e, outcomeUnknown: true, idempotencyKey: $key);
        } catch (Throwable $e) {
            // A write that is applied may have arrived whatever the client raises, this SDK's own errors included: its outcome is
            // unknown. For a read or a preview only what a PSR-18 client may throw is a failed call, and after the headers a cut body.
            if (! ($write && ! $preview) && ! $e instanceof ClientExceptionInterface && ! ($response !== null && $e instanceof RuntimeException)) {
                throw $e;
            }

            $notSent = $this->ownClient && $response === null && $e instanceof ClientExceptionInterface && self::notSent($e);
            // the client's exception holds the request and so the token: only its words and number are kept
            $token   = substr($sent->getHeaderLine('Authorization'), strlen('Bearer '));
            $words   = preg_replace('#(://)[^/@\s]*@#', '$1', strlen($token) < 8 ? $e->getMessage() : str_replace($token, '***', $e->getMessage())) ?? '';
            $errno   = $e instanceof ConnectException || $e instanceof RequestException ? ($e->getHandlerContext()['errno'] ?? null) : null;
            // an error answer that arrived and cannot be unpacked keeps its status; one the connection cut off did not arrive
            $answer  = $errno === 61 || self::cannotInflate($e) ? $response ?? ($e instanceof RequestException ? $e->getResponse() : null) : null;
            $message = 'Could not get a whole answer from the TradersPost API: ' . $words;
            // a read is safe to repeat; a write only when the request never left, otherwise it may have been applied
            $arguments = ['previous' => new TransportError($e::class, $words, $errno), 'retryable' => ! $write || $notSent, 'outcomeUnknown' => $write && ! $preview && ! $notSent, 'idempotencyKey' => $key];

            if ($answer === null || $answer->getStatusCode() < 300 || self::timedOut($e)) {
                throw self::timedOut($e) ? new TimeoutException($message, ...$arguments) : new ConnectionException($message, ...$arguments);
            }

            [$response, $body, $unread] = [$answer, '', true];
        }

        // a body that says it is encoded, and is no JSON object, was not unpacked (curl gives an empty one for an empty gzip body)
        $unread   = $unread || (self::isEncoded($response) && ! is_object(json_decode($body)));
        $response = $response->withBody(Utils::streamFor($body));

        if ($state !== null && $response->getStatusCode() < 300) {
            $state->answer         = $response;
            $state->body           = $secret ? null : $body;
            $state->idempotencyKey = $key === '' ? null : $key;
            $state->applied        = $write && ! $preview;
        }

        try {
            if ($this->onResponse !== null) {
                ($this->onResponse)($response, $sent);
            }

            if ($call?->onResponse !== null) {
                ($call->onResponse)($response, $sent);
            }
        } catch (Throwable $e) {
            // after a write, what the callback throws must not lose the key, nor read as a call that was not sent
            if (! $write || $preview) {
                throw new CallbackFailure($e);
            }

            throw self::callbackFailed($e, $response, $sent->getMethod(), $broker, $key, $secret, $unread);
        }

        if ($response->getStatusCode() < 300) {
            // only a write that is applied leaves its outcome unknown: a read and a preview change nothing
            return self::readable($response, $body, $key, $write && ! $preview, $limit, $secret, $write && ! $preview && str_ends_with($sent->getUri()->getPath(), '/rotate-webhook'));
        }

        throw ApiErrorException::fromResponse($response, $sent->getMethod(), $broker, $key, $preview, $unread);
    }

    /** Whether the zlib stream of an amphp client could not inflate the body it received. */
    private static function cannotInflate(#[\SensitiveParameter] ?Throwable $e): bool
    {
        while ($e !== null && ! str_contains($e->getMessage(), 'inflate context')) {
            $e = $e->getPrevious();
        }

        return $e !== null;
    }

    /** Whether the answer names an encoding of its body. Guzzle moves the header aside for a body it unpacks. */
    private static function isEncoded(#[\SensitiveParameter] ResponseInterface $response): bool
    {
        $encoding = strtolower($response->getHeaderLine('Content-Encoding') . $response->getHeaderLine('x-encoded-content-encoding'));

        return $encoding !== '' && $encoding !== 'identity';
    }

    /** Whether a success of this operation holds a secret (a webhook address, a stream ticket): its body is then kept on no error. */
    private static function answersSecret(#[\SensitiveParameter] RequestInterface $sent): bool
    {
        return preg_match('#/v1/(strategies/[^/]+/(webhook|rotate-webhook)|streaming/sessions)$#', $sent->getUri()->getPath()) === 1;
    }

    /** A callback that threw after the answer to a write: what the answer says about the write is kept, a success as an unknown outcome. */
    private static function callbackFailed(#[\SensitiveParameter] Throwable $e, #[\SensitiveParameter] ResponseInterface $response, string $method, bool $broker, ?string $key, bool $secret, bool $unread): ApiErrorException
    {
        $status = $response->getStatusCode();
        $failed = $status < 300 ? null : ApiErrorException::fromResponse($response, $method, $broker, $key, unread: $unread);

        $id = $response->getHeaderLine('X-Request-Id');
        $omit = $secret && $status < 300;

        return new ApiErrorException(
            // for an operation that answers a secret, what the callback threw is named and not kept: its trace holds the answer
            'The onResponse callback failed after the API answered HTTP ' . $status . ($secret ? ' (it threw ' . get_debug_type($e) . ')' : '') . '.' . ($omit ? self::LEFT_OUT : ''),
            $status,
            problemCode: $failed?->problemCode,
            problem: $failed?->problem,
            requestId: $failed?->requestId ?? ($id === '' ? null : $id),
            retryAfter: $failed?->retryAfter,
            headers: $response->getHeaders(),
            retryable: $failed?->isRetryable() ?? false,
            previous: $secret ? null : $e,
            body: $omit ? '' : (string) $response->getBody(),
            idempotencyKey: $key,
            outcomeUnknown: $failed?->outcomeUnknown ?? true,
        );
    }

    /**
     * A 2xx answer, which the API always gives as a JSON object: anything else (a page of a proxy, a body cut short, nothing) cannot be
     * read, and for a write that is applied it leaves the outcome unknown.
     *
     * @throws ApiErrorException when the answer cannot be read
     */
    private static function readable(#[\SensitiveParameter] ResponseInterface $response, #[\SensitiveParameter] string $body, ?string $key, bool $applied, ?int $limit, bool $secret, bool $rotation): ResponseInterface
    {
        $tooLarge = $limit !== null && strlen($body) > $limit;

        if ($tooLarge || ! is_object(json_decode($body))) {
            $status = $response->getStatusCode();
            $id     = $response->getHeaderLine('X-Request-Id');
            $what   = $tooLarge ? 'an answer larger than ' . $limit . ' bytes' : 'something this SDK could not read';

            throw new ApiErrorException('The API answered HTTP ' . $status . ' with ' . $what . '.' . ($secret ? self::LEFT_OUT : ''), $status, requestId: $id === '' ? null : $id, headers: $response->getHeaders(), body: $tooLarge || $secret ? '' : $body, idempotencyKey: $key, outcomeUnknown: $applied);
        }

        if ($rotation) {
            self::requireNewUrl($response, $body, $key);
        }

        // a stream of its own: a hook may have read the one of the answer to its end
        return $response->withBody(Utils::streamFor($body));
    }

    /**
     * A rotation that answers no URL is not the result that was asked for, however the URL is missing: the API keeps no secret for a
     * repeated key, and the URL may have been replaced already, so it is neither a success nor an answer to try again.
     *
     * @throws ApiErrorException with the code `secret_not_replayed`
     */
    private static function requireNewUrl(#[\SensitiveParameter] ResponseInterface $response, #[\SensitiveParameter] string $body, ?string $key): void
    {
        $data   = json_decode($body, true);
        $data   = is_array($data) ? $data : [];
        $result = is_array($data['result'] ?? null) ? $data['result'] : [];

        // a preview answered to a write is another error, and a URL of the wrong type is the decoder's
        if (($data['dry_run'] ?? null) === true || ($result['url'] ?? '') !== '') {
            return;
        }

        $applied = strtolower($response->getHeaderLine('Idempotent-Replayed')) === 'true' || ($result['replayed'] ?? false) === true || ($result['applied'] ?? false) === true;
        $status  = $response->getStatusCode();
        $id      = $response->getHeaderLine('X-Request-Id');
        $message = ($applied ? 'The webhook URL was already rotated, and this answer leaves out the new URL.' : 'The answer to the rotation had no URL.')
            . ' Read it with strategies()->getWebhook(); do not rotate again with a new key, which would replace the URL again.' . self::LEFT_OUT;

        throw new ApiErrorException($message, $status, problemCode: 'secret_not_replayed', requestId: $id === '' ? null : $id, headers: $response->getHeaders(), idempotencyKey: $key);
    }

    /**
     * The whole body of an answer; with a limit, one byte more than it at most: enough to know the answer is over it.
     *
     * @throws RuntimeException when the body cannot be read to its end
     */
    private static function bodyOf(#[\SensitiveParameter] ResponseInterface $response, ?int $limit): string
    {
        $body = $response->getBody();

        if ($limit === null) {
            return (string) $body;
        }

        if ($body->isSeekable()) {
            $body->rewind();
        }

        return Utils::copyToString($body, $limit + 1);
    }

    /** @param array<string, mixed> $options */
    public function sendAsync(#[\SensitiveParameter] RequestInterface $request, array $options = []): PromiseInterface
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
     * The body of an order without its null members: a member set to null and one left unset are the same order, so a repeat with its
     * idempotency key sends the same bytes. (In a strategy setting null does say something, and those calls are not at a broker.)
     */
    private static function withoutNulls(#[\SensitiveParameter] RequestInterface $request): RequestInterface
    {
        $body = (string) $request->getBody();
        $data = json_decode($body);

        if (! $data instanceof \stdClass) {
            return $request;
        }

        $encoded = json_encode(self::dropNulls($data), JSON_THROW_ON_ERROR);

        return $encoded === $body ? $request : $request->withBody(Utils::streamFor($encoded));
    }

    private static function dropNulls(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $object = new \stdClass();

            foreach (get_object_vars($value) as $name => $member) {
                if ($member !== null) {
                    $object->{$name} = self::dropNulls($member);
                }
            }

            return $object;
        }

        return is_array($value) ? array_map(self::dropNulls(...), $value) : $value;
    }

    /**
     * Whether the call sends an order or closes positions at a broker: create, modify or cancel an order, cancel all orders, close or
     * close all positions. Such a call is advised as repeatable only after a 429 or a failure before it was sent; a 503 that carries
     * `Retry-After` does not make it safe, and any 5xx or a 408 leaves its outcome unknown.
     */
    private static function brokerWrite(#[\SensitiveParameter] RequestInterface $request): bool
    {
        $path = $request->getUri()->getPath();

        return match (strtoupper($request->getMethod())) {
            'POST' => preg_match('~/v1/connection-accounts/[^/]+/orders$~', $path) === 1,
            'PATCH' => preg_match('~/v1/connection-accounts/[^/]+/orders/[^/]+$~', $path) === 1,
            'DELETE' => preg_match('~/v1/connection-accounts/[^/]+/(orders|positions)(/[^/]+)?$~', $path) === 1,
            default => false,
        };
    }

    /**
     * An empty id would call another route: `DELETE .../orders/` is not the cancel of one order, and curl resolves `.` and `..` away.
     *
     * @throws InvalidArgumentException
     */
    private static function requireIds(#[\SensitiveParameter] RequestInterface $request): void
    {
        $path = $request->getUri()->getPath();
        $at   = strpos($path, '/v1/');

        if ($at !== false && array_intersect(explode('/', substr($path, $at + 4)), ['', '.', '..']) !== []) {
            throw new InvalidArgumentException('An id in the path of this call is empty, "." or "..".');
        }
    }

    /**
     * @param array<mixed> $headers values by name, one or a list each
     *
     * @throws InvalidArgumentException when a value cannot be sent as it is; the value is not repeated, it may be a secret
     */
    private static function requireSendable(#[\SensitiveParameter] array $headers): void
    {
        foreach ($headers as $name => $values) {
            foreach ((array) $values as $value) {
                // a tab is allowed inside a header value
                if (! TokenSource::sendable(str_replace("\t", ' ', (string) $value))) {
                    throw new InvalidArgumentException('The ' . $name . ' header holds a line break or a character that is not printable ASCII.');
                }
            }
        }
    }

    /** Whether the call is a dry run (`dry_run=true`): it changes nothing, so it has no idempotency key. */
    private static function isPreview(#[\SensitiveParameter] RequestInterface $request): bool
    {
        parse_str($request->getUri()->getQuery(), $query);

        return in_array($query['dry_run'] ?? null, ['true', '1'], true);
    }

    /** Whether the failure is a deadline that passed: a curl timeout (error 28) or a client that says it timed out. */
    private static function timedOut(#[\SensitiveParameter] Throwable $e): bool
    {
        $errno = $e instanceof ConnectException ? ($e->getHandlerContext()['errno'] ?? 0) : 0;

        return $errno === 28 || stripos($e->getMessage(), 'timed out') !== false || stripos($e->getMessage(), 'timeout') !== false;
    }

    /** Whether nothing of the request was ever written: refused, unresolved host, failed TLS handshake or connect timeout. */
    private static function notSent(#[\SensitiveParameter] ClientExceptionInterface $e): bool
    {
        // Guzzle raises a certificate it cannot verify (errno 60) as a RequestException
        if (! $e instanceof ConnectException && ! $e instanceof RequestException) {
            return false;
        }

        if (! self::noRequestWasOnAnyConnection($e->getHandlerContext())) {
            return false;
        }

        $errno = $e->getHandlerContext()['errno'] ?? 0;

        return in_array($errno, [6, 7, 35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 83, 90], true)
            || ($errno === 28 && stripos($e->getMessage(), 'Connection timed out') !== false);
    }

    /**
     * curl sends a request again, on a new connection, when the one it reused dies unanswered, so the error of the last attempt says nothing
     * of the first. "Not sent" therefore needs proof from the whole call: no request bytes, and either no connection that was ever made
     * (curl keeps the local port of an earlier one) or a request that was never ready to go (curl keeps the time of an earlier one). The
     * size alone proves nothing: the libcurl of macOS (8.7.1) answers 0 for requests that were sent.
     *
     * @param array<array-key, mixed> $context what curl_getinfo() says of the failed call
     */
    private static function noRequestWasOnAnyConnection(array $context): bool
    {
        if (($context['request_size'] ?? 0) > 0) {
            return false;
        }

        $port = $context['local_port'] ?? null;
        $time = $context['pretransfer_time'] ?? null;

        return (is_int($port) && $port <= 0) || (is_numeric($time) && (float) $time === 0.0);
    }
}
