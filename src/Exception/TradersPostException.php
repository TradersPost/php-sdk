<?php

declare(strict_types=1);

namespace TradersPost\Exception;

use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;
use TradersPost\ApiException;
use TradersPost\Model\Problem;
use TradersPost\ObjectSerializer;

/**
 * The one exception every failed call throws, or a subclass of it: catch this to catch everything the SDK raises for a call.
 *
 * - `$status` is the HTTP status (0 when no answer arrived);
 * - `$problemCode` is the API's stable problem code (`not_found`, `validation_failed`, `rate_limited`, ...), when the API sent one;
 * - `getMessage()` is the `detail` of the problem (its `title` when there is no detail), nothing else of the answer;
 * - `$problem` is the parsed `application/problem+json` body, when there was one;
 * - `$requestId` is the id to quote to TradersPost support (from the problem or the `X-Request-Id` header);
 * - `$retryAfter` is the number of seconds the API asked to wait, when it did.
 *
 * `getCode()` is the HTTP status too. `isRetryable()` says whether the SDK's own policy would send this very call again: a write is
 * only retryable when it cannot have been applied, so a loop on `isRetryable()` never duplicates an order.
 */
class TradersPostException extends RuntimeException
{
    /**
     * @param array<array<string>> $headers the response headers, by name as the server sent it
     */
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly ?string $problemCode = null,
        public readonly ?Problem $problem = null,
        public readonly ?string $requestId = null,
        public readonly ?int $retryAfter = null,
        public readonly array $headers = [],
        private readonly bool $retryable = false,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }

    /**
     * The exception for a response that is not a success: the subclass of its status, with what the problem body says.
     *
     * @param string $method     the HTTP method of the call, which decides whether it may be sent again
     * @param bool   $brokerWrite whether the call sends an order or closes a position at the broker (see `answerAllowsRetry()`)
     */
    public static function fromResponse(ResponseInterface $response, string $method = 'GET', bool $brokerWrite = false): self
    {
        $status = $response->getStatusCode();
        $body   = (string) $response->getBody();
        $data   = json_decode($body, true);
        $data   = is_array($data) ? $data : [];
        $detail = $data['detail'] ?? null;
        $title  = $data['title'] ?? null;
        $code   = $data['code'] ?? null;
        $id     = $data['request_id'] ?? null;

        $message = is_string($detail) && $detail !== '' ? $detail : (is_string($title) && $title !== '' ? $title : 'HTTP ' . $status);
        $headers = $response->getHeaders();
        $request = $response->getHeaderLine('X-Request-Id');

        $arguments = [
            $message,
            $status,
            is_string($code) ? $code : null,
            self::problemOf($body, $data),
            is_string($id) && $id !== '' ? $id : ($request !== '' ? $request : null),
            self::retryAfterOf($response->getHeaderLine('Retry-After')),
            $headers,
            self::answerAllowsRetry($method, $response, $brokerWrite),
        ];

        return match (true) {
            $status === 401 => new AuthenticationException(...$arguments),
            $status === 402, $status === 403 => new PermissionException(...$arguments),
            $status === 400 => new BadRequestException(...$arguments),
            $status === 404 => new NotFoundException(...$arguments),
            $status === 405 => new MethodNotAllowedException(...$arguments),
            $status === 409 => new ConflictException(...$arguments),
            $status === 413 => new PayloadTooLargeException(...$arguments),
            $status === 415 => new UnsupportedMediaTypeException(...$arguments),
            $status === 422 => new ValidationException(...$arguments),
            $status === 429 => new RateLimitException(...$arguments),
            $status >= 500 => new ServerException(...$arguments),
            default => new self(...$arguments),
        };
    }

    /** The exception for what the generated client raised on its own: an answer it could not read. @internal */
    public static function fromGenerated(ApiException $exception): self
    {
        $status = (int) $exception->getCode();

        return new self(
            $status > 0 ? 'The API answered HTTP ' . $status . ' with something this SDK could not read.' : 'The answer of the API could not be read.',
            $status,
            previous: $exception,
        );
    }

    /**
     * The exception for a request the client refused to send, because an argument is not one the API accepts (a value out of range,
     * a required field missing): `$status` is 0, nothing reached the API.
     *
     * @internal
     */
    public static function fromClient(Throwable $exception): ValidationException
    {
        return new ValidationException($exception->getMessage(), 0, 'invalid_argument', previous: $exception);
    }

    /** Whether the SDK would send this call again, by its own policy (see `Transport`): never a write that may have been applied. */
    public function isRetryable(): bool
    {
        return $this->retryable;
    }

    /** Whether the API kept the Idempotency-Key of the failed call: the same key is refused with 409, send the call again with a new one. */
    public function isKeyKept(): bool
    {
        foreach ($this->headers as $name => $values) {
            if (strtolower((string) $name) === 'idempotency-key-kept') {
                return strtolower((string) ($values[0] ?? '')) === 'true';
            }
        }

        return false;
    }

    /**
     * Whether a failed answer to a call of this method may be answered by sending the call again. A read: after a 429, 502, 503 or 504.
     * A write: only when it cannot have been applied, after a 429 or a 503 that carries `Retry-After`, and never when the answer says
     * the outcome is unknown (`outcome_unknown`, `Idempotency-Key-Kept`). A write that sends an order or closes a position at the broker
     * ($brokerWrite: create or modify an order, close or close all positions) is retried only after a 429, the API's own rate limit:
     * nothing reached the broker. A missed order beats a duplicate one.
     *
     * @internal
     */
    public static function answerAllowsRetry(string $method, ResponseInterface $response, bool $brokerWrite = false): bool
    {
        $status = $response->getStatusCode();

        if ($brokerWrite && $status !== 429) {
            return false;
        }

        if (! in_array($status, [429, 502, 503, 504], true)) {
            return false;
        }

        if (! in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true) && $status !== 429 && ($status !== 503 || ! $response->hasHeader('Retry-After'))) {
            return false;
        }

        if (strtolower($response->getHeaderLine('Idempotency-Key-Kept')) === 'true') {
            return false;
        }

        $body = json_decode((string) $response->getBody(), true);

        return ! (is_array($body) && ($body['outcome_unknown'] ?? false) === true);
    }

    /** @param array<mixed> $data */
    private static function problemOf(string $body, array $data): ?Problem
    {
        if ($data === []) {
            return null;
        }

        try {
            $problem = ObjectSerializer::deserialize(json_decode($body), Problem::class);
        } catch (Throwable) {
            return null;
        }

        return $problem instanceof Problem ? $problem : null;
    }

    private static function retryAfterOf(string $header): ?int
    {
        if ($header === '') {
            return null;
        }

        if (ctype_digit($header)) {
            return (int) $header;
        }

        $date = strtotime($header);

        return $date === false ? null : max(0, $date - time());
    }
}
