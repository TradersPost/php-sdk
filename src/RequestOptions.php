<?php

declare(strict_types=1);

namespace TradersPost;

use Closure;
use TradersPost\Exception\InvalidArgumentException;

/**
 * The options of one call, the last argument of every operation: `$client->orders()->create($id, $order, options: new RequestOptions(timeout: 5.0))`.
 *
 * - `$timeout`: seconds this call may take, covering the connection, the headers and the body. It overrides the client's `timeout`. It is
 *   enforced when the client sends through Guzzle (the default, or a Guzzle client you passed); another PSR-18 client keeps its own
 *   timeouts, which you set on it. A timeout longer than a day is cut to a day.
 * - `$idempotencyKey`: the `Idempotency-Key` of a write, instead of the automatic one (an empty one is the automatic one). Printable ASCII, as every header value. A call that is not a write refuses it with an
 *   `InvalidArgumentException`: a read has no key. A repeated key answers the first result, except for `strategies()->rotateWebhook()`: the new URL
 *   is a secret the API does not keep, so the repeat throws an `ApiErrorException` with `$problemCode` `secret_not_replayed`. Read the URL
 *   with `strategies()->getWebhook()`; do not rotate again with a new key, which would replace it again.
 * - `$headers`: extra request headers, such as a trace id (`['X-Trace-Id' => 'abc']`). They never replace `Authorization`,
 *   `Content-Type`, `Accept`, `User-Agent`, `Idempotency-Key` or `Host`: naming one of them is an `InvalidArgumentException` (use
 *   `$idempotencyKey` for the key, and `baseUrl` for the host).
 * - `$onResponse`: `fn (ResponseInterface $response, RequestInterface $request): void`, called with the final answer of this call,
 *   a success or not, to read its status, headers and `X-Request-Id`. It runs after the client's own `onResponse`. What either throws after a
 *   write is raised as an `ApiErrorException` with the idempotency key (the throwable is `getPrevious()`; for a call that answers a secret, a webhook rotation or a streaming session, the message names its class and it is not kept); after a read it is raised as it is.
 *
 * There is no cancellation handle: PHP has no standard one. Stop a call with the `timeout`, or run it in a fiber you cancel.
 * The SDK never retries, so there is no `maxRetries`.
 */
final class RequestOptions
{
    private const FIXED = ['authorization', 'content-type', 'accept', 'user-agent', 'idempotency-key', 'host'];

    /** Cut to `MAX_TIMEOUT`, so that a huge one is not turned into an immediate one. */
    public readonly ?float $timeout;

    /** Null for an empty one: the write then gets a random key. */
    public readonly ?string $idempotencyKey;

    public readonly ?Closure $onResponse;

    private const MAX_TIMEOUT = 86400.0;

    /**
     * @param array<string, string>                                                              $headers
     * @param (callable(\Psr\Http\Message\ResponseInterface, \Psr\Http\Message\RequestInterface): void)|null $onResponse
     *
     * @throws InvalidArgumentException when the timeout is not positive, or a header is one the SDK owns
     */
    public function __construct(
        ?float $timeout = null,
        ?string $idempotencyKey = null,
        #[\SensitiveParameter] public readonly array $headers = [],
        ?callable $onResponse = null,
    ) {
        if ($timeout !== null && (is_nan($timeout) || $timeout <= 0)) {
            throw new InvalidArgumentException('timeout must be positive.');
        }

        $this->timeout        = $timeout === null ? null : min($timeout, self::MAX_TIMEOUT);
        $this->idempotencyKey = $idempotencyKey === null || trim($idempotencyKey) === '' ? null : $idempotencyKey;

        foreach ($headers as $name => $value) {
            if (in_array(strtolower((string) $name), self::FIXED, true)) {
                throw new InvalidArgumentException(sprintf('The header %s is set by the SDK and cannot be replaced%s.', $name, strtolower((string) $name) === 'idempotency-key' ? ': use the idempotencyKey option' : ''));
            }
        }

        $this->onResponse = $onResponse === null ? null : $onResponse(...);
    }
}
