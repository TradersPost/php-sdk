<?php

declare(strict_types=1);

namespace TradersPost\OAuth;

use TradersPost\Internal\Hidden;

/**
 * The sign-in page to send the person to, and what to keep until they come back. Keep `$codeVerifier` and `$state` where the redirect
 * can find them (a session on the server, never the browser's address).
 *
 * @property-read string $codeVerifier
 */
final class AuthorizationRequest implements \JsonSerializable
{
    private readonly Hidden $verifier;

    /**
     * @param string $url          the page to send the person to
     * @param string $state        to be compared with the `state` of the redirect (`OAuth::parseCallback()` does)
     * @param string $codeVerifier the secret half of the PKCE pair; `OAuth::exchange()` sends it
     */
    public function __construct(
        #[\SensitiveParameter] public readonly string $url,
        #[\SensitiveParameter] public readonly string $state,
        #[\SensitiveParameter]
        string $codeVerifier,
    ) {
        $this->verifier = Hidden::of($codeVerifier);
    }

    /** The secret is read as a property, and is none: no dumper, array cast or `var_export` finds it. */
    public function __get(string $name): mixed
    {
        return match ($name) {
            'codeVerifier' => $this->verifier->reveal(),
            default => throw new \Error('Undefined property: ' . self::class . '::$' . $name),
        };
    }

    public function __isset(string $name): bool
    {
        return $name === 'codeVerifier';
    }

    public function __set(string $name, #[\SensitiveParameter] mixed $value): void
    {
        throw new \Error('Cannot modify ' . self::class . '::$' . $name);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['url' => $this->url, 'state' => $this->state, 'codeVerifier' => '***'];
    }

    public function __toString(): string
    {
        return sprintf('AuthorizationRequest{url: %s, state: %s}', $this->url, $this->state);
    }

    /** @return array<string, mixed> everything but the code verifier, which `json_encode()` never writes */
    public function jsonSerialize(): array
    {
        return ['url' => $this->url, 'state' => $this->state];
    }

    /** @return never `serialize()` would write the code verifier: keep the verifier and the state in the session yourself */
    public function __serialize(): array
    {
        throw new \LogicException('An AuthorizationRequest is not serialized: it holds the code verifier. Keep its state and verifier in the session and rebuild it with the constructor.');
    }
}
