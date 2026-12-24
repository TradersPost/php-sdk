<?php

declare(strict_types=1);

namespace TradersPost\OAuth;

/** What the API says about itself as a resource (RFC 9728): which authorization servers issue its tokens. */
final class ProtectedResourceMetadata
{
    /**
     * @param list<string> $authorizationServers
     * @param list<string> $scopesSupported
     * @param list<string> $bearerMethodsSupported
     */
    public function __construct(
        public readonly string $resource = '',
        public readonly array $authorizationServers = [],
        public readonly array $scopesSupported = [],
        public readonly array $bearerMethodsSupported = [],
    ) {
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @internal
     */
    public static function fromArray(#[\SensitiveParameter] array $data): self
    {
        return new self(
            Json::string($data, 'resource'),
            Json::strings($data, 'authorization_servers'),
            Json::strings($data, 'scopes_supported'),
            Json::strings($data, 'bearer_methods_supported'),
        );
    }
}
