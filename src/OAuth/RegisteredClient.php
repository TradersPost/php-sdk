<?php

declare(strict_types=1);

namespace TradersPost\OAuth;

use TradersPost\Internal\Hidden;

/**
 * The app the server made on `OAuth::register()`. The secret is in the answer once. Printing or serializing the object never shows it.
 *
 * @property-read string|null $clientSecret
 */
final class RegisteredClient implements \JsonSerializable
{
    private readonly ?Hidden $secret;

    /**
     * @param list<string> $redirectUris
     * @param list<string> $grantTypes
     * @param list<string> $responseTypes
     */
    public function __construct(
        public readonly string $clientId,
        #[\SensitiveParameter]
        ?string $clientSecret = null,
        public readonly int $clientIdIssuedAt = 0,
        public readonly int $clientSecretExpiresAt = 0,
        public readonly string $clientName = '',
        public readonly array $redirectUris = [],
        public readonly array $grantTypes = [],
        public readonly array $responseTypes = [],
        public readonly string $tokenEndpointAuthMethod = '',
    ) {
        $this->secret = $clientSecret === null ? null : Hidden::of($clientSecret);
    }

    /** The secret is read as a property, and is none: no dumper, array cast or `var_export` finds it. */
    public function __get(string $name): mixed
    {
        return match ($name) {
            'clientSecret' => $this->secret?->reveal(),
            default => throw new \Error('Undefined property: ' . self::class . '::$' . $name),
        };
    }

    public function __isset(string $name): bool
    {
        return ($name === 'clientSecret' && $this->secret !== null);
    }

    public function __set(string $name, #[\SensitiveParameter] mixed $value): void
    {
        throw new \Error('Cannot modify ' . self::class . '::$' . $name);
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @internal
     */
    public static function fromArray(#[\SensitiveParameter] array $data): self
    {
        $secret = Json::string($data, 'client_secret');

        return new self(
            Json::string($data, 'client_id'),
            $secret === '' ? null : $secret,
            Json::int($data, 'client_id_issued_at'),
            Json::int($data, 'client_secret_expires_at'),
            Json::string($data, 'client_name'),
            Json::strings($data, 'redirect_uris'),
            Json::strings($data, 'grant_types'),
            Json::strings($data, 'response_types'),
            Json::string($data, 'token_endpoint_auth_method'),
        );
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['clientId' => $this->clientId, 'clientSecret' => $this->clientSecret === null ? null : '***', 'clientName' => $this->clientName, 'redirectUris' => $this->redirectUris];
    }

    public function __toString(): string
    {
        return sprintf('RegisteredClient{clientId: %s, clientName: %s}', $this->clientId, json_encode($this->clientName));
    }

    /** @return array<string, mixed> everything but the secret, which `json_encode()` never writes */
    public function jsonSerialize(): array
    {
        return ['clientId' => $this->clientId, 'clientIdIssuedAt' => $this->clientIdIssuedAt, 'clientSecretExpiresAt' => $this->clientSecretExpiresAt, 'clientName' => $this->clientName, 'redirectUris' => $this->redirectUris, 'grantTypes' => $this->grantTypes, 'responseTypes' => $this->responseTypes, 'tokenEndpointAuthMethod' => $this->tokenEndpointAuthMethod];
    }

    /** @return never `serialize()` would write the secret: store the fields you need and make the object again with the constructor */
    public function __serialize(): array
    {
        throw new \LogicException('A RegisteredClient is not serialized: it holds a secret. Store its fields and rebuild it with the constructor.');
    }
}
