<?php

declare(strict_types=1);

namespace TradersPost\Internal;

use Amp\CancelledException;
use Closure;
use Throwable;
use TradersPost\Exception\TokenProviderException;
use WeakMap;

/**
 * Where the access token of a call comes from: a fixed one, or the application's `tokenProvider`, asked each time and never cached.
 *
 * @internal
 */
final class TokenSource
{
    /** @var WeakMap<self, string>|null fixed tokens, held outside the objects: `var_export` and a dumper show every property */
    private static ?WeakMap $fixed = null;

    private function __construct(private readonly ?Closure $provider)
    {
    }

    public static function fixed(#[\SensitiveParameter] string $token): self
    {
        $source = new self(null);
        self::$fixed ??= new WeakMap();
        self::$fixed[$source] = $token;

        return $source;
    }

    public static function provided(callable $provider): self
    {
        return new self(Closure::fromCallable($provider));
    }

    /** Whether a value can be a header: printable ASCII only. A line break would end the header, and the HTTP library's error would print it. */
    public static function sendable(#[\SensitiveParameter] string $token): bool
    {
        return preg_match('/[^\x20-\x7E]/', $token) !== 1;
    }

    /**
     * @throws TokenProviderException when the provider throws or does not return a token
     * @throws CancelledException
     */
    public function token(): string
    {
        if ($this->provider === null) {
            return self::$fixed[$this] ?? throw new TokenProviderException('There is no token.');
        }

        try {
            $token = ($this->provider)();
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
        return ['token' => $this->provider === null ? '***' : 'provider'];
    }
}
