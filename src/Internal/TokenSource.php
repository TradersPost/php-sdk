<?php

declare(strict_types=1);

namespace TradersPost\Internal;

use Amp\CancelledException;
use Closure;
use Throwable;
use TradersPost\Exception\TokenProviderException;

/**
 * Where the access token of a call comes from: a fixed one, or the application's `tokenProvider`, asked each time and never cached.
 *
 * @internal
 */
final class TokenSource
{
    private function __construct(private readonly ?string $fixed, private readonly ?Closure $provider)
    {
    }

    public static function fixed(#[\SensitiveParameter] string $token): self
    {
        return new self($token, null);
    }

    public static function provided(callable $provider): self
    {
        return new self(null, Closure::fromCallable($provider));
    }

    /** A token with a line break or another control character cannot be a header, and the HTTP library's error would print it. */
    public static function sendable(#[\SensitiveParameter] string $token): bool
    {
        return preg_match('/[\x00-\x1F\x7F]/', $token) !== 1;
    }

    /**
     * @throws TokenProviderException when the provider throws or does not return a token
     * @throws CancelledException
     */
    public function token(): string
    {
        if ($this->fixed !== null) {
            return $this->fixed;
        }

        try {
            $token = ($this->provider ?? throw new TokenProviderException('There is no token provider.'))();
        } catch (CancelledException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new TokenProviderException('The token provider failed (' . $e::class . '), so the call was not sent.', $e);
        }

        $token = is_string($token) ? trim($token) : '';

        if ($token === '' || ! self::sendable($token)) {
            throw new TokenProviderException('The token provider did not return a token that can be sent, so the call was not sent.');
        }

        return $token;
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['token' => $this->fixed === null ? 'provider' : '***'];
    }
}
