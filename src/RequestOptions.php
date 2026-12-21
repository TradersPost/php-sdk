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
 *   timeouts, which you set on it.
 * - `$idempotencyKey`: the `Idempotency-Key` of a write, instead of the automatic one. A call that is not a write refuses it with an
 *   `InvalidArgumentException`: a read has no key.
 * - `$headers`: extra request headers, such as a trace id (`['X-Trace-Id' => 'abc']`). They never replace `Authorization`,
 *   `Content-Type`, `Accept`, `User-Agent` or `Idempotency-Key`: naming one of them is an `InvalidArgumentException` (use `$idempotencyKey`).
 * - `$onResponse`: `fn (ResponseInterface $response, RequestInterface $request): void`, called with the final answer of this call,
 *   a success or not, to read its status, headers and `X-Request-Id`. It runs after the client's own `onResponse`.
 *
 * There is no cancellation handle: PHP has no standard one. Stop a call with the `timeout`, or run it in a fiber you cancel.
 * The SDK never retries, so there is no `maxRetries`.
 */
final class RequestOptions
{
    private const FIXED = ['authorization', 'content-type', 'accept', 'user-agent', 'idempotency-key'];

    public readonly ?Closure $onResponse;

    /**
     * @param array<string, string>                                                              $headers
     * @param (callable(\Psr\Http\Message\ResponseInterface, \Psr\Http\Message\RequestInterface): void)|null $onResponse
     *
     * @throws InvalidArgumentException when the timeout is not positive, the key is empty, or a header is one the SDK owns
     */
    public function __construct(
        public readonly ?float $timeout = null,
        public readonly ?string $idempotencyKey = null,
        public readonly array $headers = [],
        ?callable $onResponse = null,
    ) {
        if ($timeout !== null && $timeout <= 0) {
            throw new InvalidArgumentException('timeout must be positive.');
        }

        if ($idempotencyKey !== null && trim($idempotencyKey) === '') {
            throw new InvalidArgumentException('idempotencyKey must not be empty.');
        }

        foreach ($headers as $name => $value) {
            if (in_array(strtolower((string) $name), self::FIXED, true)) {
                throw new InvalidArgumentException(sprintf('The header %s is set by the SDK and cannot be replaced%s.', $name, strtolower((string) $name) === 'idempotency-key' ? ': use the idempotencyKey option' : ''));
            }
        }

        $this->onResponse = $onResponse === null ? null : $onResponse(...);
    }
}
