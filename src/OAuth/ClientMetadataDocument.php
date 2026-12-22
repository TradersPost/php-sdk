<?php

declare(strict_types=1);

namespace TradersPost\OAuth;

use TradersPost\Exception\InvalidArgumentException;

/**
 * The JSON an app hosts at its own https address to use that address as its client id, with no registration
 * (`client_id_metadata_document_supported`). The server fetches it when someone first approves the app. It is always a public app.
 */
final class ClientMetadataDocument
{
    private const MAX_CLIENT_ID_LENGTH   = 100;
    private const MAX_CLIENT_NAME_LENGTH = 100;
    private const MAX_REDIRECT_LENGTH    = 2048;

    /** Schemes the browser runs or loads itself, so they never reach an app (the list of the server). */
    private const BROWSER_SCHEMES = ['javascript', 'vbscript', 'data', 'blob', 'file', 'filesystem', 'about', 'ftp', 'ws', 'wss'];

    /**
     * @param string       $clientId     the address the document is served from: https, up to 100 characters, with a path and no query, fragment, user information or dot segment (`/./`, `/../`)
     * @param string       $clientName   shown on the approval screen, up to 100 characters
     * @param list<string> $redirectUris 1 to 20 addresses: https, http on a loopback host (`localhost`, `127.0.0.1`, `[::1]`), or a private-use scheme such as `com.example.app:/oauth2redirect`, with no fragment or user information (the rules of the server)
     * @param string|null  $clientUri    optional, as in RFC 7591
     * @param string|null  $logoUri      optional, as in RFC 7591
     */
    public function __construct(
        public readonly string $clientId,
        public readonly string $clientName,
        public readonly array $redirectUris,
        public readonly ?string $clientUri = null,
        public readonly ?string $logoUri = null,
    ) {
    }

    /**
     * Validates the document and writes it with the fixed fields a public app has.
     *
     * @throws InvalidArgumentException when a rule of the document is broken
     */
    public function toJson(): string
    {
        self::assertDocumentUri($this->clientId);

        if (trim($this->clientName) === '' || strlen($this->clientName) > self::MAX_CLIENT_NAME_LENGTH) {
            throw new InvalidArgumentException('A client metadata document needs a client_name of 1 to 100 characters.');
        }

        $count = count($this->redirectUris);

        if ($count < 1 || $count > 20) {
            throw new InvalidArgumentException('A client metadata document needs 1 to 20 redirect_uris.');
        }

        foreach ($this->redirectUris as $redirectUri) {
            self::assertRedirectUri($redirectUri);
        }

        $document = [
            'client_id'                  => $this->clientId,
            'client_name'                => $this->clientName,
            'redirect_uris'              => array_values($this->redirectUris),
            'grant_types'                => ['authorization_code', 'refresh_token'],
            'response_types'             => ['code'],
            'token_endpoint_auth_method' => ClientAuthMethod::NONE->value,
        ];

        if ($this->clientUri !== null && $this->clientUri !== '') {
            $document['client_uri'] = $this->clientUri;
        }

        if ($this->logoUri !== null && $this->logoUri !== '') {
            $document['logo_uri'] = $this->logoUri;
        }

        return json_encode($document, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @throws InvalidArgumentException */
    private static function assertDocumentUri(string $clientId): void
    {
        $invalid = 'The client id of a client metadata document is the https address it is served from, up to 100 characters, with a path and no query, fragment or user information.';

        if ($clientId === '' || strlen($clientId) > self::MAX_CLIENT_ID_LENGTH || preg_match('/[\\x00-\x20\x7f\\\\#?]/', $clientId) === 1) {
            throw new InvalidArgumentException($invalid);
        }

        $parts = parse_url($clientId);

        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '' || ! isset($parts['path']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException($invalid);
        }

        foreach (explode('/', $parts['path']) as $segment) {
            if (in_array(rawurldecode($segment), ['.', '..'], true)) {
                throw new InvalidArgumentException('The client id of a client metadata document has a dot segment in its path.');
            }
        }
    }

    /** @throws InvalidArgumentException */
    private static function assertRedirectUri(string $redirectUri): void
    {
        if ($redirectUri === '' || strlen($redirectUri) > self::MAX_REDIRECT_LENGTH || preg_match('/[\\x00-\x20\x7f\\\\]/', $redirectUri) === 1) {
            throw new InvalidArgumentException('A redirect URI must be 1 to 2048 characters, with no whitespace, control character or backslash.');
        }

        $parts  = parse_url($redirectUri);
        $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';
        $host   = is_array($parts) ? ($parts['host'] ?? '') : '';

        if (! is_array($parts) || $scheme === '') {
            throw new InvalidArgumentException('Each redirect URI must have a scheme and host.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('A redirect URI must not contain user information.');
        }

        if (isset($parts['fragment']) || str_contains($redirectUri, '#')) {
            throw new InvalidArgumentException('A redirect URI must not contain a fragment.');
        }

        if ($host === '') {
            // RFC 8252 section 7.1: a private-use scheme is a reverse domain name and has a path; no web or browser scheme goes without a host.
            if (in_array($scheme, ['http', 'https'], true) || in_array($scheme, self::BROWSER_SCHEMES, true) || ! str_contains($scheme, '.') || ! isset($parts['path']) || $parts['path'] === '') {
                throw new InvalidArgumentException('Each redirect URI must have a scheme and host.');
            }

            return;
        }

        if ($scheme === 'http' && ! in_array(strtolower($host), ['localhost', '127.0.0.1', '[::1]'], true)) {
            throw new InvalidArgumentException('A redirect URI may use http only for loopback hosts (localhost, 127.0.0.1, [::1]).');
        }

        if (in_array($scheme, self::BROWSER_SCHEMES, true)) {
            throw new InvalidArgumentException('A redirect URI must use https, loopback http, or an application scheme.');
        }
    }
}
