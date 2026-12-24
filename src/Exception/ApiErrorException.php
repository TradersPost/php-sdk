<?php

declare(strict_types=1);

namespace TradersPost\Exception;

use Psr\Http\Message\ResponseInterface;
use Throwable;
use TradersPost\ApiException;
use TradersPost\Model\Problem;
use TradersPost\ObjectSerializer;

/**
 * The API answered with a failure: catch this to catch every answer that is not a success. Its subclasses name the common statuses
 * (`BadRequestException` 400 and `ValidationException` 422, `AuthenticationException` 401, `PaymentRequiredException` 402,
 * `PermissionException` 403, `NotFoundException` 404, `ConflictException` 409, `RateLimitException` 429, `ServerException` 5xx); any
 * other status (405, 410, 413 ...) is an `ApiErrorException` itself, never lost.
 *
 * - `$status` is the HTTP status, and `getCode()` too;
 * - `$problemCode` is the API's stable problem code (`not_found`, `validation_failed`, `rate_limited`, ...), when the API sent one;
 * - `getMessage()` is the `detail` of the problem (its `title` when there is no detail), nothing else of the answer;
 * - `$problem` is the parsed `application/problem+json` body, when there was one;
 * - `$headers` are all the response headers, as the server sent them, and `$body` is the raw body, empty when it was cut off or could not be
 *   unpacked. For a success of an operation that answers a secret
 *   (`getWebhook()`, `rotateWebhook()`, a streaming session) `$body` is always empty, and the message says so;
 * - `$requestId` is the id to quote to TradersPost support (from the problem or the `X-Request-Id` header);
 * - `$retryAfter` is the seconds the API asked to wait (a `Retry-After` of delta-seconds or an HTTP date), null when it did not.
 *
 * See `TradersPostException` for `isRetryable()`, `$outcomeUnknown` and `$idempotencyKey`.
 */
class ApiErrorException extends TradersPostException
{
    /** @param array<array<string>> $headers the response headers, by name as the server sent it */
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly ?string $problemCode = null,
        public readonly ?Problem $problem = null,
        public readonly ?string $requestId = null,
        public readonly ?float $retryAfter = null,
        #[\SensitiveParameter] public readonly array $headers = [],
        bool $retryable = false,
        ?Throwable $previous = null,
        #[\SensitiveParameter] public readonly string $body = '',
        ?string $idempotencyKey = null,
        bool $outcomeUnknown = false,
    ) {
        parent::__construct($message, $previous, $retryable, $outcomeUnknown, $idempotencyKey, $status);
    }

    /**
     * The exception for a response that is not a success: the subclass of its status, with what the problem body says.
     *
     * @param string      $method         the HTTP method of the call, which decides what `isRetryable()` and `$outcomeUnknown` say
     * @param bool        $brokerWrite    whether the call sends an order or closes a position at the broker (see `judge()`)
     * @param string|null $idempotencyKey the key that was sent with the call
     * @param bool        $preview        whether the call is a dry run, whose outcome is never unknown
     * @param bool        $unread         whether the body could not be unpacked or read: after a 5xx it may have said the outcome is unknown
     *
     * @internal
     */
    public static function fromResponse(#[\SensitiveParameter] ResponseInterface $response, string $method = 'GET', bool $brokerWrite = false, ?string $idempotencyKey = null, bool $preview = false, bool $unread = false): self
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
        $request = $response->getHeaderLine('X-Request-Id');
        [$retryable, $unknown] = self::judge($method, $response, $brokerWrite);

        // What the answer to a write says is believed on any status; a read changes nothing, and neither does a preview.
        $kept = strtolower($response->getHeaderLine('Idempotency-Key-Kept')) === 'true';

        if ($preview) {
            $unknown = false;
        } elseif (! in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true) && ($kept || ($unread && $status >= 500) || ($data['outcome_unknown'] ?? false) === true || ($status === 409 && ($code === 'idempotency_in_progress' || ! is_string($code) || $code === '')))) {
            // A key in progress (409) or kept does not say whether the first call was applied, and a 409 with no readable code may be one.
            [$retryable, $unknown] = [false, true];
        }

        $arguments = [
            'message'        => $message,
            'status'         => $status,
            'problemCode'    => is_string($code) ? $code : null,
            'problem'        => self::problemOf($body, $data),
            'requestId'      => is_string($id) && $id !== '' ? $id : ($request !== '' ? $request : null),
            'retryAfter'     => self::retryAfterOf($response->getHeaderLine('Retry-After')),
            'headers'        => $response->getHeaders(),
            'retryable'      => $retryable,
            'body'           => $body,
            'idempotencyKey' => $idempotencyKey,
            'outcomeUnknown' => $unknown,
        ];

        return match (true) {
            $status === 400 => new BadRequestException(...$arguments),
            $status === 401 => new AuthenticationException(...$arguments),
            $status === 402 => new PaymentRequiredException(...$arguments),
            $status === 403 => new PermissionException(...$arguments),
            $status === 404 => new NotFoundException(...$arguments),
            $status === 409 => new ConflictException(...$arguments),
            $status === 422 => new ValidationException(...$arguments),
            $status === 429 => new RateLimitException(...$arguments),
            $status >= 500 => new ServerException(...$arguments),
            default => new self(...$arguments),
        };
    }

    /** The exception for what the generated client raised on its own: an answer it could not read. @internal */
    public static function fromGenerated(#[\SensitiveParameter] ApiException $exception): self
    {
        $status = (int) $exception->getCode();

        return new self(
            $status > 0 ? 'The API answered HTTP ' . $status . ' with something this SDK could not read.' : 'The answer of the API could not be read.',
            $status,
            previous: $exception,
        );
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
     * What a failed answer to a call of this method says about sending it again: `[retryable, outcomeUnknown]`, never both true. This is the
     * one rule of all nine SDKs (the Python SDK's `_advice` is its reference).
     *
     * A 429 may be repeated by anyone: the API's own rate limit applied nothing. A read may also be repeated after a 502, 503 or 504 and its
     * outcome is never unknown. A write may be repeated only where it cannot have been applied: a 503 that carries `Retry-After` and says
     * neither `outcome_unknown` in its body nor `Idempotency-Key-Kept: true`. The outcome of a write is unknown where it may have been
     * applied and nothing says it was not: a 408, a bare 502, 503 or 504, and a 503 that says so. Any other status (a plain 500 included) is
     * neither: the API answered and the call can be judged by its status. `fromResponse()` adds the one rule that is not about the status:
     * a write whose answer says `outcome_unknown`, or keeps the Idempotency-Key, is unknown on any.
     *
     * A write that sends an order or closes a position at the broker ($brokerWrite: create, modify or cancel an order, cancel all orders,
     * close or close all positions) is repeatable only after a 429: any 5xx and a 408 leave its outcome unknown, whatever `Retry-After` or the
     * body says. A missed order beats a duplicate one.
     *
     * @return array{bool, bool}
     *
     * @internal
     */
    public static function judge(string $method, #[\SensitiveParameter] ResponseInterface $response, bool $brokerWrite = false): array
    {
        $status = $response->getStatusCode();

        if ($status === 429) {
            return [true, false];
        }

        if (in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return [in_array($status, [502, 503, 504], true), false];
        }

        if ($brokerWrite && ($status >= 500 || $status === 408)) {
            return [false, true];
        }

        if (in_array($status, [502, 503, 504], true)) {
            $body   = json_decode((string) $response->getBody(), true);
            $says   = is_array($body) && ($body['outcome_unknown'] ?? false) === true;
            $kept   = strtolower($response->getHeaderLine('Idempotency-Key-Kept')) === 'true';
            $repeat = $status === 503 && $response->hasHeader('Retry-After') && ! $says && ! $kept;

            return [$repeat, ! $repeat];
        }

        return [false, $status === 408];
    }

    /** @param array<mixed> $data */
    private static function problemOf(#[\SensitiveParameter] string $body, #[\SensitiveParameter] array $data): ?Problem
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

    /** The seconds a `Retry-After` header asks to wait (delta-seconds or an HTTP date), null when it says neither. @internal */
    public static function retryAfterOf(string $header): ?float
    {
        if ($header === '') {
            return null;
        }

        // Ten years at most: a hostile or absurd number is not a wait anyone can honour.
        if (ctype_digit($header)) {
            return min((float) $header, 315360000.0);
        }

        // An HTTP date starts with the name of the day: strtotime() would read "-5" as a time zone.
        $date = preg_match('/^[A-Za-z]{3,9},? /', $header) === 1 ? strtotime($header) : false;

        return $date === false ? null : (float) min(max(0, $date - time()), 315360000);
    }
}
