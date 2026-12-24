<?php

declare(strict_types=1);

namespace TradersPost\OAuth;

/** What the authorization server says about itself (RFC 8414), as `OAuth::discover()` reads it. */
final class OAuthMetadata
{
    /**
     * @param list<string> $scopesSupported
     * @param list<string> $responseTypesSupported
     * @param list<string> $grantTypesSupported
     * @param list<string> $codeChallengeMethodsSupported
     * @param list<string> $tokenEndpointAuthMethodsSupported
     */
    public function __construct(
        public readonly string $issuer = '',
        public readonly string $authorizationEndpoint = '',
        public readonly string $tokenEndpoint = '',
        public readonly string $registrationEndpoint = '',
        public readonly array $scopesSupported = [],
        public readonly array $responseTypesSupported = [],
        public readonly array $grantTypesSupported = [],
        public readonly array $codeChallengeMethodsSupported = [],
        public readonly array $tokenEndpointAuthMethodsSupported = [],
        public readonly bool $authorizationResponseIssParameterSupported = false,
        public readonly bool $clientIdMetadataDocumentSupported = false,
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
            Json::string($data, 'issuer'),
            Json::string($data, 'authorization_endpoint'),
            Json::string($data, 'token_endpoint'),
            Json::string($data, 'registration_endpoint'),
            Json::strings($data, 'scopes_supported'),
            Json::strings($data, 'response_types_supported'),
            Json::strings($data, 'grant_types_supported'),
            Json::strings($data, 'code_challenge_methods_supported'),
            Json::strings($data, 'token_endpoint_auth_methods_supported'),
            ($data['authorization_response_iss_parameter_supported'] ?? false) === true,
            ($data['client_id_metadata_document_supported'] ?? false) === true,
        );
    }
}
