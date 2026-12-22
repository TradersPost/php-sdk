<?php

declare(strict_types=1);

namespace TradersPost\OAuth;

use TradersPost\Exception\TradersPostException;

/**
 * What the OAuth helpers raise when an endpoint refuses the request (RFC 6749 section 5.2: `$errorCode` is `invalid_grant`,
 * `invalid_client`, `invalid_scope`, `invalid_target`, `temporarily_unavailable` ...), when the person refused the approval
 * (`access_denied` on the redirect), or when the redirect is not the answer to this request (`state_mismatch`, `issuer_mismatch`).
 * It is not an `ApiErrorException`, which is for the API under `/v1`. A failure to reach the server is not one either: it is a
 * `ConnectionException` or a `TimeoutException`. `isRetryable()` is true for a 429 only: the code or the refresh token is not spent by it.
 */
class OAuthException extends TradersPostException
{
    /** A redirect whose state is not the one of the authorization request: it belongs to another sign-in, so its code is not used. */
    public const STATE_MISMATCH = 'state_mismatch';

    /** A redirect from another authorization server than the one asked (RFC 9207), or with no issuer. */
    public const ISSUER_MISMATCH = 'issuer_mismatch';

    /** A redirect that carries neither a code nor an error. */
    public const MISSING_CODE = 'missing_code';

    /** An answer of an OAuth endpoint that is not the JSON the standard describes. */
    public const BAD_RESPONSE = 'bad_response';

    /**
     * @param string      $errorCode   the `error` of the answer, or one of the constants above
     * @param string      $description the `error_description`, for a person to read
     * @param int         $status      the HTTP status of the answer, 0 for an error found on a redirect
     * @param float|null  $retryAfter  seconds the server asked to wait (the 429 of the token endpoint), null when it did not say
     * @param string|null $challenge   the `WWW-Authenticate` header of the answer, which names the scheme a client must authenticate with
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly string $description = '',
        public readonly int $status = 0,
        public readonly ?float $retryAfter = null,
        public readonly ?string $challenge = null,
    ) {
        $message = 'oauth ' . $errorCode;

        if ($description !== '') {
            $message .= ': ' . $description;
        }

        if ($status !== 0) {
            $message .= ' (HTTP ' . $status . ')';
        }

        parent::__construct($message, retryable: $status === 429);
    }
}
