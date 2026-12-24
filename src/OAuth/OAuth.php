<?php

declare(strict_types=1);

namespace TradersPost\OAuth;

use DateTimeImmutable;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Stream as PsrStream;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface as HttpClient;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Throwable;
use TradersPost\Client;
use TradersPost\Exception\ConfigurationException;
use TradersPost\Exception\ConnectionException;
use TradersPost\Exception\InvalidArgumentException;
use TradersPost\Exception\TimeoutException;
use TradersPost\Exception\TransportError;
use TradersPost\Internal\BoundedSink;
use TradersPost\Internal\CaFile;
use TradersPost\Internal\Hidden;
use TradersPost\Internal\Traces;

/**
 * The sign-in of an app that acts for other people (OAuth 2.1 authorization code with PKCE): it builds the authorization request,
 * reads the redirect, trades the code for tokens and renews them. It needs no token and no `Client`: pass the access token it returns
 * as the token of `new Client(...)`. It holds no state that a call changes, so one object serves every call of a process.
 *
 * It sends no bearer token, follows no redirect (a token request is never repeated at another address, since it carries a secret), and
 * never puts a secret or a token in an exception message. Every address it uses is `https`, except `http` for the machine you are on
 * (`localhost`, `127.0.0.1`, `[::1]`), and none carries user information, whitespace, a control character or a backslash.
 *
 * Where a secret could leave the process in a stack trace: a transport exception is never chained as the cause of the ones it raises,
 * since it carries the request and so its body. Arguments are masked in traces from PHP 8.2 on (`#[\SensitiveParameter]`); PHP 8.1 ignores
 * the attribute, so keep `zend.exception_ignore_args=On` (the production default) there.
 */
final class OAuth
{
    /** The address of the API when none is given. */
    public const DEFAULT_BASE_URL = 'https://api.traderspost.io';

    /** The sign-in page of the production API. */
    public const DEFAULT_AUTHORIZATION_URL = 'https://app.traderspost.io/oauth/authorize';

    /** The most an OAuth endpoint's answer is read to: they are small, and a larger one is not one of theirs. */
    private const BODY_LIMIT = 1048576;

    /** Nanoseconds in which the answer in hand is read, however late the client that made the call was. */
    private const RECEIVED_GRACE = 100_000_000;

    /** The longest timeout, in seconds, that is taken as given: a longer one is cut to it. */
    public const MAX_TIMEOUT = 3600.0;

    /** Ten years: the most a lifetime or a wait that a server names is believed (a larger or hostile number would overflow the clock). */
    private const MAX_SECONDS = 315360000;

    private readonly string $baseUrl;
    private readonly ClientAuthMethod $clientAuth;
    private readonly ?Hidden $secret;
    private readonly ?HttpClient $httpClient;
    private readonly float $timeout;
    private readonly ?string $authorizationEndpoint;
    private readonly ?string $tokenEndpoint;
    private readonly ?string $registrationEndpoint;
    private readonly ?string $caFile;
    private ?HttpClient $defaultClient = null;

    /**
     * @param string|null           $baseUrl               the API address (`DEFAULT_BASE_URL` when omitted); the token and registration endpoints are found under it unless named below
     * @param string                $clientId              the app: a registered id, or the https address of its client metadata document
     * @param string|null           $clientSecret          the secret of a confidential app, null for a public one; keep it out of source control
     * @param ClientAuthMethod|null $clientAuth            how the secret is sent; `CLIENT_SECRET_POST` when there is a secret, else `NONE`
     * @param HttpClient|null       $httpClient            the PSR-18 client that sends the requests (a Guzzle client keeps its own timeouts and proxy and is told to follow no redirect; configure any other client to follow none, since a token request carries the secret); Guzzle by default
     * @param float                 $timeout               seconds a request may take in all, headers and answer included: the default client enforces it (with ext-curl), and it bounds the reading of the answer of any client (one the client already holds in full is kept, however late it came); positive and finite, and cut to `MAX_TIMEOUT` (3600) when longer
     * @param string|null           $authorizationEndpoint overrides the sign-in page; `withMetadata()` sets it from what the server said about itself
     * @param string|null           $tokenEndpoint         overrides `{baseUrl}/oauth/token`
     * @param string|null           $registrationEndpoint  overrides `{baseUrl}/oauth/register`
     * @param string|null           $caFile                a PEM bundle of the certificate authorities to trust (a private CA), as for the `Client`; used by the default client, a given `$httpClient` keeps its own TLS settings
     *
     * @throws ConfigurationException for a base URL or an endpoint (null leaves it unset, an empty one is refused) that is not an https address (http is allowed for localhost, 127.0.0.1 and [::1]) or one with user information, whitespace, a control character or a backslash, a timeout that is not positive and finite, or a secret method without a secret
     */
    public function __construct(
        #[\SensitiveParameter]
        ?string $baseUrl = null,
        private readonly string $clientId = '',
        #[\SensitiveParameter]
        ?string $clientSecret = null,
        ?ClientAuthMethod $clientAuth = null,
        ?HttpClient $httpClient = null,
        float $timeout = 30.0,
        #[\SensitiveParameter]
        ?string $authorizationEndpoint = null,
        #[\SensitiveParameter]
        ?string $tokenEndpoint = null,
        #[\SensitiveParameter]
        ?string $registrationEndpoint = null,
        ?string $caFile = null,
    ) {
        $baseUrl = rtrim($baseUrl ?? self::DEFAULT_BASE_URL, '/');

        self::requireHttps($baseUrl, 'The base URL');

        // the endpoints are appended to it
        if (strpbrk($baseUrl, '?#') !== false) {
            throw new ConfigurationException('The base URL of the OAuth helpers must not hold a query or a fragment.');
        }

        foreach (['The authorization endpoint' => $authorizationEndpoint, 'The token endpoint' => $tokenEndpoint, 'The registration endpoint' => $registrationEndpoint] as $what => $endpoint) {
            if ($endpoint !== null) {
                self::requireHttps($endpoint, $what);
            }
        }

        if (is_nan($timeout) || is_infinite($timeout) || $timeout <= 0) {
            throw new ConfigurationException('timeout must be a positive, finite number of seconds.');
        }

        $secret     = $clientSecret === null || $clientSecret === '' ? null : $clientSecret;
        $clientAuth ??= $secret === null ? ClientAuthMethod::NONE : ClientAuthMethod::CLIENT_SECRET_POST;

        if ($clientAuth !== ClientAuthMethod::NONE && $secret === null) {
            throw new ConfigurationException('The client authentication method ' . $clientAuth->value . ' needs a client secret.');
        }

        $this->secret                = $secret === null ? null : Hidden::of($secret);
        $this->baseUrl               = $baseUrl;
        $this->clientAuth            = $clientAuth;
        $this->httpClient            = $httpClient;
        $this->timeout               = min($timeout, self::MAX_TIMEOUT);
        $this->authorizationEndpoint = $authorizationEndpoint;
        $this->tokenEndpoint         = $tokenEndpoint;
        $this->registrationEndpoint  = $registrationEndpoint;
        $this->caFile                = CaFile::check($caFile);
    }

    /**
     * The same helpers with the endpoints the server announced (see `discover()`). An endpoint the document leaves out or leaves blank
     * keeps the one you configured.
     *
     * @throws ConfigurationException when the issuer or an endpoint is not an https address (http is allowed for the machine you are on)
     */
    public function withMetadata(OAuthMetadata $metadata): self
    {
        if ($metadata->issuer !== '') {
            self::requireHttps($metadata->issuer, 'The issuer');
        }

        return new self(
            $this->baseUrl,
            $this->clientId,
            $this->secret?->reveal(),
            $this->clientAuth,
            $this->httpClient,
            $this->timeout,
            self::nonEmpty($metadata->authorizationEndpoint) ?? $this->authorizationEndpoint,
            self::nonEmpty($metadata->tokenEndpoint) ?? $this->tokenEndpoint,
            self::nonEmpty($metadata->registrationEndpoint) ?? $this->registrationEndpoint,
            $this->caFile,
        );
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl, 'clientId' => $this->clientId, 'clientSecret' => $this->secret === null ? null : '***', 'clientAuth' => $this->clientAuth->value];
    }

    public function __toString(): string
    {
        return sprintf('OAuth{baseUrl: %s, clientId: %s, clientAuth: %s}', $this->baseUrl, $this->clientId, $this->clientAuth->value);
    }

    /** @return never `serialize()` would write the client secret: make the helpers again from your settings */
    public function __serialize(): array
    {
        throw new \LogicException('The OAuth helpers are not serialized: they hold the client secret. Make them again from your settings.');
    }

    /**
     * Reads the authorization server's description from the API host (`/.well-known/oauth-authorization-server`, RFC 8414).
     *
     * @throws OAuthException       when the server refuses, answers something that is not JSON, or names an issuer that is not exactly the address it was read from (RFC 8414, `bad_response`)
     * @throws ConnectionException  when the server cannot be reached
     * @throws TimeoutException     when the deadline passes
     */
    public function discover(): OAuthMetadata
    {
        $metadata = OAuthMetadata::fromArray($this->getJson($this->baseUrl . '/.well-known/oauth-authorization-server'));

        if ($metadata->issuer === '') {
            throw new OAuthException(OAuthException::BAD_RESPONSE, 'The authorization server description names no issuer.', 200);
        }

        // Exactly: the issuer is the address the document was read from, as the helpers use it (the base URL has no trailing slash).
        if ($metadata->issuer === $this->baseUrl) {
            return $metadata;
        }

        throw new OAuthException(OAuthException::BAD_RESPONSE, 'The authorization server description names the issuer ' . self::printable($metadata->issuer) . ', not ' . $this->baseUrl . ' (the base URL without a trailing slash, compared exactly).', 200);
    }

    /** Reads the API's description as a resource (`/.well-known/oauth-protected-resource`, RFC 9728). */
    public function protectedResource(): ProtectedResourceMetadata
    {
        return $this->protectedResourceAt($this->baseUrl . '/.well-known/oauth-protected-resource');
    }

    /**
     * Reads it from the address a 401 named (see `resourceMetadataUrl()`).
     *
     * @throws InvalidArgumentException when the address is not https (http is allowed for the machine you are on)
     */
    public function protectedResourceAt(string $metadataUrl): ProtectedResourceMetadata
    {
        try {
            self::requireHttps($metadataUrl, 'The protected resource metadata address');
        } catch (ConfigurationException $e) {
            throw new InvalidArgumentException($e->getMessage());
        }

        return ProtectedResourceMetadata::fromArray($this->getJson($metadataUrl));
    }

    /**
     * The `resource_metadata` of the WWW-Authenticate header of a 401 or 403 (RFC 9728), where a client that knows only the API finds
     * its authorization server; null when the header does not carry one.
     */
    public static function resourceMetadataUrl(string $wwwAuthenticate): ?string
    {
        return preg_match('/resource_metadata="([^"]+)"/i', $wwwAuthenticate, $match) === 1 ? $match[1] : null;
    }

    /**
     * Makes an app (`POST /oauth/register`, RFC 7591), with no login and no review.
     *
     * @param string|null  $name         shown on the approval screen, up to 100 characters
     * @param list<string> $redirectUris 1 to 20 addresses: https, http on a loopback host, or a private-use scheme such as `com.example.app:/oauth2redirect`
     * @param ClientAuthMethod $clientAuth `NONE` (a public app that uses PKCE) or `CLIENT_SECRET_POST` (a confidential app that gets a secret)
     *
     * @throws InvalidArgumentException for no redirect URI or a method the server does not register (`CLIENT_SECRET_BASIC`), before anything is sent
     */
    public function register(?string $name, array $redirectUris, ClientAuthMethod $clientAuth = ClientAuthMethod::NONE): RegisteredClient
    {
        if ($redirectUris === []) {
            throw new InvalidArgumentException('An app needs at least one redirect URI.');
        }

        if ($clientAuth === ClientAuthMethod::CLIENT_SECRET_BASIC) {
            throw new InvalidArgumentException('An app registers with the client authentication method none or client_secret_post.');
        }

        $payload = ['redirect_uris' => array_values($redirectUris), 'token_endpoint_auth_method' => $clientAuth->value];

        if ($name !== null && $name !== '') {
            $payload['client_name'] = $name;
        }

        $request = $this->request('POST', $this->registrationEndpoint ?? $this->baseUrl . '/oauth/register', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'application/json');
        $client  = RegisteredClient::fromArray($this->send($request));

        if ($client->clientId === '') {
            throw new OAuthException(OAuthException::BAD_RESPONSE, 'The registration answer has no client_id.', 200);
        }

        return $client;
    }

    /** A random PKCE code verifier (RFC 7636): 43 characters of the unreserved set, from 32 random bytes. */
    public static function newCodeVerifier(): string
    {
        return self::randomToken(32);
    }

    /** The S256 challenge of a verifier: the Base64 URL encoding, without padding, of its SHA-256. */
    public static function codeChallenge(#[\SensitiveParameter] string $verifier): string
    {
        return self::base64Url(hash('sha256', $verifier, true));
    }

    /**
     * Builds the authorization request with S256 PKCE and a state. It sends nothing. The authorization endpoint is the production page
     * unless the configuration names another (`withMetadata()`).
     *
     * @param string                $redirectUri where the person comes back to: one the app registered, exactly
     * @param iterable<Scope|string> $scopes     the permissions to ask for; none asks for the read scopes only (`read:account`, `read:trading`)
     * @param string|null           $state       ties the answer to this request; null makes a random one (the better choice)
     * @param string|null           $resource    RFC 8707: the API address; the server accepts only `https://api.traderspost.io/`, so leave it out unless a server asks
     *
     * @throws InvalidArgumentException for no client id, no redirect URI, or another server than the production one with no sign-in page
     */
    public function newAuthorizationRequest(string $redirectUri, iterable $scopes = [], #[\SensitiveParameter] ?string $state = null, ?string $resource = null): AuthorizationRequest
    {
        if ($this->clientId === '') {
            throw new InvalidArgumentException('An authorization request needs the client id of the app.');
        }

        if ($redirectUri === '') {
            throw new InvalidArgumentException('An authorization request needs a redirect URI.');
        }

        $endpoint = $this->authorizationEndpoint;

        if ($endpoint === null) {
            if ($this->baseUrl !== self::DEFAULT_BASE_URL) {
                throw new InvalidArgumentException('Another server than ' . self::DEFAULT_BASE_URL . ' says where its sign-in page is: use discover() and withMetadata().');
            }

            $endpoint = self::DEFAULT_AUTHORIZATION_URL;
        }

        $verifier = self::newCodeVerifier();
        $state    = $state === null || $state === '' ? self::randomToken(24) : $state;
        $query    = [
            'response_type'         => 'code',
            'client_id'             => $this->clientId,
            'redirect_uri'          => $redirectUri,
            'state'                 => $state,
            'code_challenge'        => self::codeChallenge($verifier),
            'code_challenge_method' => 'S256',
        ];
        $scope    = Scope::join($scopes);

        if ($scope !== '') {
            $query['scope'] = $scope;
        }

        if ($resource !== null && $resource !== '') {
            $query['resource'] = $resource;
        }

        return new AuthorizationRequest($endpoint . (str_contains($endpoint, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986), $state, $verifier);
    }

    /**
     * Reads the address the person came back to and returns the authorization code. It refuses, with an `OAuthException` and before
     * anything else, a redirect whose state is not the one of the request (`state_mismatch`) or whose `iss` is not the issuer of the
     * authorization server (`issuer_mismatch`, RFC 9207), and a `state` or `iss` that is given twice is no answer either; then it raises the server's own refusal (`access_denied` when the person said
     * no) or, when there is none (or the code is given twice), refuses with `missing_code`; else it returns the code. The code works once.
     *
     * @param string $state  the `state` of the `AuthorizationRequest`
     * @param string $issuer the `issuer` of `discover()`
     *
     * @throws InvalidArgumentException when the state or the issuer to compare with is empty, or the redirect is not an absolute address (a path, an empty text)
     * @throws OAuthException           for a redirect that is not the answer to the request, or that carries an error or no code
     */
    public static function parseCallback(#[\SensitiveParameter] string $callbackUrl, #[\SensitiveParameter] string $state, string $issuer): string
    {
        if ($state === '' || $issuer === '') {
            throw new InvalidArgumentException('parseCallback needs the state of the request and the issuer of the server.');
        }

        if (preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*:[^\s]/', $callbackUrl) !== 1 || parse_url($callbackUrl) === false) {
            throw new InvalidArgumentException('parseCallback needs the whole address the person came back to, with its scheme.');
        }

        [$query, $repeated] = self::queryOf($callbackUrl);

        if (isset($repeated['state']) || ! hash_equals($state, $query['state'] ?? '')) {
            throw new OAuthException(OAuthException::STATE_MISMATCH, 'The redirect does not belong to the sign-in that was started, so it was ignored.');
        }

        if (isset($repeated['iss']) || ! hash_equals($issuer, $query['iss'] ?? '')) {
            throw new OAuthException(OAuthException::ISSUER_MISMATCH, 'The redirect came from another authorization server than ' . $issuer . '.');
        }

        if (($query['error'] ?? '') !== '') {
            throw new OAuthException($query['error'], $query['error_description'] ?? '');
        }

        if (isset($repeated['code']) || ($query['code'] ?? '') === '') {
            throw new OAuthException(OAuthException::MISSING_CODE, isset($repeated['code']) ? 'The redirect carries more than one code.' : 'The redirect carries no code.');
        }

        return $query['code'];
    }

    /**
     * Trades the code for tokens. A code works once: using it again is an `invalid_grant` that also revokes what it issued. After a
     * timeout, a connection error or an answer that cannot be used (a 5xx, not JSON, too large), take the code as spent.
     *
     * @param string      $redirectUri  the one of the authorization request, exactly
     * @param string      $codeVerifier the one of the `AuthorizationRequest`
     * @param string|null $resource     optional (RFC 8707), as in the request
     *
     * @throws InvalidArgumentException before anything is sent, for a missing code or redirect URI or a verifier the standard does not allow
     * @throws OAuthException           when the server refuses
     */
    public function exchange(#[\SensitiveParameter] string $code, string $redirectUri, #[\SensitiveParameter] string $codeVerifier, ?string $resource = null): TokenSet
    {
        if ($code === '' || $redirectUri === '') {
            throw new InvalidArgumentException('An exchange needs the code and the redirect URI.');
        }

        if (preg_match('/^[A-Za-z0-9\-._~]{43,128}\z/', $codeVerifier) !== 1) {
            throw new InvalidArgumentException('The code verifier must be 43 to 128 characters of A-Z a-z 0-9 - . _ ~');
        }

        $form = ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirectUri, 'code_verifier' => $codeVerifier];

        if ($resource !== null && $resource !== '') {
            $form['resource'] = $resource;
        }

        return $this->token($form, null);
    }

    /**
     * Renews the access token. The refresh token rotates: store the one in the result. A server that answers none keeps the old one
     * valid, so the result carries it. After a timeout, a connection error or an answer that cannot be used (a 5xx, not JSON, too
     * large), take the refresh token as spent: sign the person in again rather than send it twice.
     *
     * @param iterable<Scope|string> $scopes asks for fewer scopes than the grant has; a scope the grant never had is an `invalid_scope`
     *
     * @throws InvalidArgumentException before anything is sent, for no refresh token
     * @throws OAuthException           when the server refuses
     */
    public function refresh(#[\SensitiveParameter] string $refreshToken, iterable $scopes = [], ?string $resource = null): TokenSet
    {
        if ($refreshToken === '') {
            throw new InvalidArgumentException('A refresh needs the refresh token.');
        }

        $form  = ['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken];
        $scope = Scope::join($scopes);

        if ($scope !== '') {
            $form['scope'] = $scope;
        }

        if ($resource !== null && $resource !== '') {
            $form['resource'] = $resource;
        }

        return $this->token($form, $refreshToken);
    }

    /** @param array<string, string> $form */
    private function token(#[\SensitiveParameter] array $form, #[\SensitiveParameter] ?string $previousRefresh): TokenSet
    {
        $headers = [];

        if ($this->clientAuth === ClientAuthMethod::CLIENT_SECRET_BASIC) {
            // The id is in the Basic header, and Basic and a secret in the body are never both.
            $headers['Authorization'] = 'Basic ' . base64_encode(self::formEncode($this->clientId) . ':' . self::formEncode($this->secret?->reveal() ?? ''));
        } else {
            $form['client_id'] = $this->clientId;

            if ($this->clientAuth === ClientAuthMethod::CLIENT_SECRET_POST) {
                $form['client_secret'] = $this->secret?->reveal() ?? '';
            }
        }

        $request = $this->request('POST', $this->tokenEndpoint ?? $this->baseUrl . '/oauth/token', http_build_query($form, '', '&', PHP_QUERY_RFC1738), 'application/x-www-form-urlencoded', $headers);
        $answer  = $this->send($request);
        $access  = $answer['access_token'] ?? null;

        if (! is_string($access) || $access === '') {
            throw new OAuthException(OAuthException::BAD_RESPONSE, 'The token answer has no access_token.', 200);
        }

        // Only the access token is required: the code is spent when this answer arrives, so a quirk of another field must not lose it.
        $type = Json::string($answer, 'token_type');

        if ($type !== '' && strcasecmp($type, 'bearer') !== 0) {
            throw new OAuthException(OAuthException::BAD_RESPONSE, 'The token answer has a token type that is not bearer.', 200);
        }

        $refresh   = Json::string($answer, 'refresh_token');
        $expiresIn = Json::number($answer, 'expires_in');
        $scopes    = preg_split('/\s+/', trim(Json::string($answer, 'scope')), -1, PREG_SPLIT_NO_EMPTY);

        return new TokenSet(
            $access,
            $type !== '' ? $type : 'Bearer',
            $refresh !== '' ? $refresh : $previousRefresh,
            $scopes === false ? [] : $scopes,
            // 0 or less is a token that is over now, not one that never ends; no number, or one that is not a number, is no expiry.
            $expiresIn === null ? null : (new DateTimeImmutable())->setTimestamp(time() + ($expiresIn > 0 ? (int) min($expiresIn, (float) self::MAX_SECONDS) : 0)),
        );
    }

    /**
     * The parameters of the query of a redirect address, with the first of a name that repeats, and the names that did. It reads the text after the first `?`
     * itself: the address may use a private-use scheme (`com.example.app:/oauth2redirect?...`), and `parse_str` would rewrite the dots
     * and spaces of a name.
     *
     * @return array{array<string, string>, array<string, true>}
     */
    private static function queryOf(#[\SensitiveParameter] string $url): array
    {
        $fragment = strpos($url, '#');

        if ($fragment !== false) {
            $url = substr($url, 0, $fragment);
        }

        $mark     = strpos($url, '?');
        $out      = [];
        $repeated = [];

        if ($mark === false) {
            return [$out, $repeated];
        }

        foreach (explode('&', substr($url, $mark + 1)) as $pair) {
            if ($pair === '') {
                continue;
            }

            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $name           = urldecode($name);

            if (array_key_exists($name, $out)) {
                $repeated[$name] = true;
            } else {
                $out[$name] = urldecode($value);
            }
        }

        return [$out, $repeated];
    }

    private static function randomToken(int $bytes): string
    {
        return self::base64Url(random_bytes($bytes));
    }

    private static function base64Url(#[\SensitiveParameter] string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function nonEmpty(?string $value): ?string
    {
        return $value === null || $value === '' ? null : $value;
    }

    /** What of an address may be printed: the scheme, host and port, never user information, a path or a control character. */
    private static function printable(string $url): string
    {
        $parts = parse_url($url);
        $host  = is_array($parts) ? ($parts['host'] ?? '') : '';

        if ($host === '') {
            return '(an address that is not valid)';
        }

        $text = strtolower($parts['scheme'] ?? '') . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');

        return substr((string) preg_replace('/[^\x21-\x7e]/', '?', $text), 0, 100);
    }

    /** The host and port of a request, for the messages: never user information. */
    private static function originOf(#[\SensitiveParameter] Request $request): string
    {
        $uri = $request->getUri();

        return $uri->getHost() . ($uri->getPort() !== null ? ':' . $uri->getPort() : '');
    }

    /** Form-urlencoding of one part of a Basic credential: a space is `+`, only `A-Z a-z 0-9 - . _ ~` stay, the rest is `%XX` in capitals. */
    private static function formEncode(#[\SensitiveParameter] string $value): string
    {
        return str_replace('%20', '+', rawurlencode($value));
    }

    /**
     * @throws ConfigurationException unless the address is `https`, or `http` for `localhost`, `127.0.0.1` or `[::1]`; or when it holds
     *                                user information, whitespace, a control character or a backslash (a transport and a parser can
     *                                read such an address as two different hosts). The address is never put in the message.
     */
    private static function requireHttps(#[\SensitiveParameter] string $url, string $what): void
    {
        if (preg_match('/[\\\\\x00-\x20\x7f]/', $url) === 1) {
            throw new ConfigurationException($what . ' of the OAuth helpers must not contain whitespace, a control character or a backslash.');
        }

        $parts  = parse_url($url);
        $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';
        $host   = is_array($parts) ? strtolower($parts['host'] ?? '') : '';

        if (is_array($parts) && (isset($parts['user']) || isset($parts['pass']))) {
            throw new ConfigurationException($what . ' of the OAuth helpers must not contain user information.');
        }

        if ($host !== '' && ($scheme === 'https' || ($scheme === 'http' && ($host === 'localhost' || $host === '127.0.0.1' || $host === '[::1]')))) {
            return;
        }

        throw new ConfigurationException($what . ' of the OAuth helpers must be an https address (http only for localhost, 127.0.0.1 and [::1]).');
    }

    /** @param array<string, string> $headers */
    private function request(string $method, string $url, #[\SensitiveParameter] string $body, string $contentType, #[\SensitiveParameter] array $headers = []): Request
    {
        // The address is parsed on its own and the exception is not chained: the trace of one raised while the request is made holds the body.
        return new Request($method, self::uri($url), $headers + ['Content-Type' => $contentType], $body);
    }

    private function newDefaultClient(): GuzzleClient
    {
        // A new connection for each call: curl sends a request again when a kept connection turns out to be dead, and a refresh token or a
        // code that arrives twice revokes the grant.
        $options = ['timeout' => $this->timeout, 'connect_timeout' => min($this->timeout, 10.0), 'decode_content' => false, 'curl' => [\CURLOPT_FRESH_CONNECT => true]];

        if ($this->caFile !== null) {
            $options['verify'] = $this->caFile;
        }

        // Only curl bounds the whole transfer: the timeout of the stream handler is the one of each read, which a server that sends a
        // header line at a time never reaches.
        if (function_exists('curl_exec')) {
            $options['handler'] = HandlerStack::create(new CurlHandler());
        }

        return new GuzzleClient($options);
    }

    /** @return array<array-key, mixed> */
    private function getJson(string $url): array
    {
        return $this->send(new Request('GET', self::uri($url)));
    }

    private static function uri(string $url): Uri
    {
        try {
            return new Uri($url);
        } catch (\InvalidArgumentException) {
            throw new InvalidArgumentException('The OAuth address is not an address.');
        }
    }

    /**
     * Sends the request without a bearer token, follows no redirect, and reads an answer of 2xx as a JSON object and any other as an
     * `OAuthException`.
     *
     * @return array<array-key, mixed>
     */
    private function send(#[\SensitiveParameter] Request $request): array
    {
        $deadline = hrtime(true) + (int) ($this->timeout * 1_000_000_000);
        // identity: an answer that is compressed is not read through a decoder that could be made to grow past the limit or the deadline.
        $request = $request
            ->withHeader('Accept', 'application/json')
            ->withHeader('Accept-Encoding', 'identity')
            ->withHeader('User-Agent', 'traderspost-php/' . Client::VERSION);
        $host    = self::originOf($request);
        $http    = $this->httpClient ?? ($this->defaultClient ??= $this->newDefaultClient());
        $sink    = null;
        $head    = null;

        try {
            if ($http === $this->defaultClient && $this->defaultClient !== null) {
                // The curl handler: its timeout is the one of the whole transfer, the headers too, and the answer goes to a sink that is cut at the limit.
                $sink     = new BoundedSink(Utils::streamFor(fopen('php://temp', 'w+')), self::BODY_LIMIT + 1);
                $response = $http->send($request, ['allow_redirects' => false, 'http_errors' => false, 'sink' => $sink, 'on_headers' => static function (#[\SensitiveParameter] ResponseInterface $answer) use (&$head): void {
                    $head = $answer;
                }]);
            } elseif ($http instanceof GuzzleClient) {
                $response = $http->send($request, ['allow_redirects' => false, 'http_errors' => false, 'stream' => true]);
            } else {
                $response = $http->sendRequest($request);
            }
        } catch (ClientExceptionInterface $e) {
            if ($sink !== null && $sink->overflowed()) {
                throw new OAuthException(OAuthException::BAD_RESPONSE, 'The answer of ' . $host . ' is larger than ' . self::BODY_LIMIT . ' bytes.', 200);
            }

            // The connection can break after a whole answer: it holds the only copy of a rotated refresh token. An object that is cut
            // anywhere inside is no JSON, so it is never taken for a whole one.
            if ($request->getMethod() === 'POST' && $head !== null && $head->getStatusCode() < 300) {
                $received = (string) $sink;

                if (json_decode($received) instanceof \stdClass) {
                    return (array) json_decode($received, true);
                }
            }

            $message = 'The OAuth request to ' . $host . ' failed: ' . self::withoutSecrets($e->getMessage(), $request);

            // The cause is not chained: a transport exception carries the request, whose body holds the secret, the code and the verifier.
            throw self::timedOut($e) ? new TimeoutException($message) : new ConnectionException($message);
        } catch (Throwable $e) {
            // a given client may raise anything: a call that carried a token or a code is a failed call like any other, and spent
            if ($request->getMethod() !== 'POST' || $e instanceof \Amp\CancelledException || $e instanceof \Error) {
                Traces::withoutArguments($e); // raised inside the client, whose frames hold the request

                throw $e;
            }

            $words = self::withoutSecrets($e->getMessage(), $request);

            throw new ConnectionException('The OAuth request to ' . $host . ' failed: ' . $words, previous: new TransportError($e::class, $words));
        }

        $status = $response->getStatusCode();

        try {
            // A client that overran may hand over a complete answer after the deadline, and it may hold the only copy of a rotated
            // refresh token: what is already there is still read. A body that is still arriving is cut off after this moment.
            $body = self::read($response->getBody(), max($deadline, hrtime(true) + self::RECEIVED_GRACE), self::lengthOf($response));
        } catch (TimeoutException $e) {
            throw new TimeoutException('The OAuth answer of ' . $host . ' was not complete within ' . $this->timeout . ' seconds.');
        } catch (Throwable $e) {
            throw new ConnectionException('The OAuth answer of ' . $host . ' could not be read: ' . $e->getMessage());
        }

        if ($body === null) {
            throw new OAuthException(OAuthException::BAD_RESPONSE, 'The answer of ' . $host . ' is larger than ' . self::BODY_LIMIT . ' bytes.', $status);
        }

        if ($status >= 300) {
            $decoded = json_decode($body, true);
            $error   = is_array($decoded) ? Json::string($decoded, 'error') : '';
            $retry   = self::retryAfterOf($response->getHeaderLine('Retry-After'));
            $header  = $response->getHeaderLine('WWW-Authenticate');
            $header  = $header === '' ? null : $header;

            if ($error !== '' && is_array($decoded)) {
                throw new OAuthException($error, Json::string($decoded, 'error_description'), $status, $retry, $header);
            }

            throw new OAuthException(OAuthException::BAD_RESPONSE, $host . ' answered ' . $status . ' with no OAuth error', $status, $retry, $header);
        }

        $decoded = json_decode($body) instanceof \stdClass ? json_decode($body, true) : null;

        if (! is_array($decoded)) {
            throw new OAuthException(OAuthException::BAD_RESPONSE, 'The answer of ' . $host . ' is not a JSON object.', $status);
        }

        return $decoded;
    }

    /** What a client said, without what the request carried: it may quote the body or a header. */
    private static function withoutSecrets(string $words, #[\SensitiveParameter] Request $request): string
    {
        parse_str((string) $request->getBody(), $form);
        $secrets = [(string) $request->getBody(), substr($request->getHeaderLine('Authorization'), strlen('Basic '))];

        foreach (['code', 'code_verifier', 'refresh_token', 'client_secret'] as $field) {
            $secrets[] = is_string($form[$field] ?? null) ? $form[$field] : '';
        }

        $secrets = array_filter($secrets, static fn (#[\SensitiveParameter] string $secret): bool => strlen($secret) >= 8);
        // also as each one is written in a form body
        $words = str_replace([...$secrets, ...array_map(urlencode(...), $secrets)], '***', $words);

        return preg_replace('#(://)[^/@\s]*@#', '$1', $words) ?? '';
    }

    /** The bytes the body has, when the answer says so of the very bytes that are read: a compressed body is counted before it is decoded. */
    private static function lengthOf(#[\SensitiveParameter] ResponseInterface $response): ?int
    {
        $length   = $response->getHeaderLine('Content-Length');
        $encoding = strtolower($response->getHeaderLine('Content-Encoding'));

        if (! ctype_digit($length) || ($encoding !== '' && $encoding !== 'identity') || $response->hasHeader('Transfer-Encoding')) {
            return null;
        }

        return (int) $length <= self::BODY_LIMIT ? (int) $length : null;
    }

    /**
     * Reads the answer up to the limit, and gives up at the deadline (`hrtime(true)` nanoseconds): a body that drips a byte at a time must
     * not outlast the timeout. Null when the answer is larger than the limit.
     *
     * @throws TimeoutException when the deadline passes before the body ends
     */
    private static function read(StreamInterface $stream, int $deadline, ?int $length): ?string
    {
        // A socket stream (the one of the stream handler of Guzzle) has a timeout of its own for each read, which a slow drip never reaches:
        // take the resource, and shorten that timeout to what is left before the deadline, so that no single read blocks past it. Only a
        // plain stream over a socket is taken so: a decorator (a decoded answer) is read through its own read(), and the deadline is
        // checked between its chunks.
        $resource = $stream::class === PsrStream::class && $stream->getMetadata('timed_out') !== null ? $stream->detach() : null;
        $body     = '';

        while (true) {
            if ($length !== null && strlen($body) >= $length) {
                return $body; // all of it, though the server may keep the connection open
            }

            $left = $deadline - hrtime(true);

            if ($left <= 0) {
                throw new TimeoutException('The deadline passed while the answer was read.');
            }

            $size = min(65536, self::BODY_LIMIT + 1 - strlen($body), $length === null ? PHP_INT_MAX : $length - strlen($body));

            if (is_resource($resource)) {
                stream_set_timeout($resource, intdiv($left, 1_000_000_000), intdiv($left % 1_000_000_000, 1000));

                $chunk = fread($resource, $size);
                $ended = feof($resource);
            } else {
                $chunk = $stream->read($size);
                $ended = $stream->eof();
            }

            $body .= $chunk === false ? '' : $chunk;

            if (strlen($body) > self::BODY_LIMIT) {
                return null;
            }

            if ($ended) {
                return $body;
            }

            if ($chunk === false || $chunk === '') {
                if (is_resource($resource) && (stream_get_meta_data($resource)['timed_out'] ?? false)) {
                    throw new TimeoutException('The deadline passed while the answer was read.');
                }

                return $body;
            }
        }
    }

    /** Whether the failure is a deadline that passed: a curl timeout (error 28) or a client that says it timed out. */
    private static function timedOut(#[\SensitiveParameter] ClientExceptionInterface $e): bool
    {
        $errno = $e instanceof ConnectException ? ($e->getHandlerContext()['errno'] ?? 0) : 0;

        return $errno === 28 || stripos($e->getMessage(), 'timed out') !== false || stripos($e->getMessage(), 'timeout') !== false;
    }

    /** The seconds of a `Retry-After` of delta-seconds or an HTTP date, null when there is none. */
    private static function retryAfterOf(string $header): ?float
    {
        if ($header === '') {
            return null;
        }

        if (ctype_digit($header)) {
            return min((float) $header, (float) self::MAX_SECONDS);
        }

        // An HTTP date starts with the name of the day: strtotime() would read "-5" as a time zone.
        $date = preg_match('/^[A-Za-z]{3,9},? /', $header) === 1 ? strtotime($header) : false;

        return $date === false ? null : (float) min(max(0, $date - time()), self::MAX_SECONDS);
    }
}
