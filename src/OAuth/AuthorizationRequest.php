<?php

declare(strict_types=1);

namespace TradersPost\OAuth;

/**
 * The sign-in page to send the person to, and what to keep until they come back. Keep `$codeVerifier` and `$state` where the redirect
 * can find them (a session on the server, never the browser's address).
 */
final class AuthorizationRequest implements \JsonSerializable
{
    /**
     * @param string $url          the page to send the person to
     * @param string $state        to be compared with the `state` of the redirect (`OAuth::parseCallback()` does)
     * @param string $codeVerifier the secret half of the PKCE pair; `OAuth::exchange()` sends it
     */
    public function __construct(
        public readonly string $url,
        public readonly string $state,
        #[\SensitiveParameter]
        public readonly string $codeVerifier,
    ) {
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
