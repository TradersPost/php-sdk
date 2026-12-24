<?php

declare(strict_types=1);

namespace TradersPost\Tests;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TradersPost\Client;
use TradersPost\Exception\ConfigurationException;
use TradersPost\Exception\ConnectionException;
use TradersPost\Exception\InvalidArgumentException;
use TradersPost\Exception\TimeoutException;
use TradersPost\Exception\TradersPostException;
use TradersPost\OAuth\ClientAuthMethod;
use TradersPost\OAuth\ClientMetadataDocument;
use TradersPost\OAuth\OAuth;
use TradersPost\OAuth\OAuthException;
use TradersPost\OAuth\AuthorizationRequest;
use TradersPost\OAuth\OAuthMetadata;
use TradersPost\OAuth\RegisteredClient;
use TradersPost\OAuth\Scope;
use TradersPost\OAuth\TokenSet;

/** The OAuth helpers against a stub transport: what they put on the wire and how they read the answers, with the vectors every SDK shares. */
final class OAuthTest extends TestCase
{
    private const GOOD_TOKEN = '{"access_token":"a1","token_type":"Bearer","expires_in":3600,"refresh_token":"r2","scope":"read:account read:trading"}';

    /** @return array<string, mixed> */
    private static function vectors(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/oauth-vectors.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, string> $headers */
    private static function json(int $status, string $body, array $headers = []): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'] + $headers, $body);
    }

    private static function oauth(StubHttpClient $http, string $clientId = 'app-1', ?string $secret = null, ?ClientAuthMethod $auth = null): OAuth
    {
        return new OAuth('https://api.example', $clientId, $secret, $auth, $http);
    }

    /** @return array<string, string> */
    private static function form(Request|\Psr\Http\Message\RequestInterface $request): array
    {
        parse_str((string) $request->getBody(), $form);

        return array_map('strval', $form);
    }

    private static function verifier(): string
    {
        return self::vectors()['pkce']['verifier'];
    }

    public function testTheCodeChallengeIsTheOneOfTheRfc7636Example(): void
    {
        $pkce = self::vectors()['pkce'];

        $this->assertSame($pkce['challenge'], OAuth::codeChallenge($pkce['verifier']));
    }

    public function testACodeVerifierIsRandomAndAllowedByTheStandard(): void
    {
        $first  = OAuth::newCodeVerifier();
        $second = OAuth::newCodeVerifier();

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9\-._~]{43}$/', $first);
        $this->assertNotSame($first, $second);
    }

    public function testTheScopesAndTheDefaultsAreTheOnesOfTheApi(): void
    {
        $vectors = self::vectors();

        $this->assertSame($vectors['scopes'], array_map(static fn (Scope $s): string => $s->value, Scope::cases()));
        $this->assertSame($vectors['defaultScopes'], array_map(static fn (Scope $s): string => $s->value, Scope::defaults()));
    }

    public function testAnAuthorizationRequestCarriesPkceAndAState(): void
    {
        $oauth   = new OAuth(clientId: 'app-1');
        $request = $oauth->newAuthorizationRequest('https://app.example/cb', [Scope::READ_ACCOUNT, Scope::WRITE_TRADING_LIVE], resource: 'https://api.traderspost.io/');

        $this->assertStringStartsWith(OAuth::DEFAULT_AUTHORIZATION_URL . '?', $request->url);

        parse_str((string) parse_url($request->url, PHP_URL_QUERY), $query);

        $this->assertSame([
            'response_type'         => 'code',
            'client_id'             => 'app-1',
            'redirect_uri'          => 'https://app.example/cb',
            'state'                 => $request->state,
            'code_challenge'        => OAuth::codeChallenge($request->codeVerifier),
            'code_challenge_method' => 'S256',
            'scope'                 => 'read:account write:trading:live',
            'resource'              => 'https://api.traderspost.io/',
        ], $query);
        $this->assertGreaterThanOrEqual(32, strlen($request->state));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9\-._~]{43}$/', $request->codeVerifier);
    }

    public function testAnAuthorizationRequestWithoutScopesLeavesThemOutSoTheServerAsksForTheReadOnes(): void
    {
        $request = (new OAuth(clientId: 'app-1'))->newAuthorizationRequest('https://app.example/cb', state: 'mine');

        parse_str((string) parse_url($request->url, PHP_URL_QUERY), $query);

        $this->assertArrayNotHasKey('scope', $query);
        $this->assertArrayNotHasKey('resource', $query);
        $this->assertSame('mine', $query['state']);
    }

    public function testAnAuthorizationRequestForAnotherServerNeedsItsSignInPage(): void
    {
        $oauth = new OAuth('http://127.0.0.1:9', 'app-1');

        try {
            $oauth->newAuthorizationRequest('https://app.example/cb');
            $this->fail('another server has no default sign-in page');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $oauth   = $oauth->withMetadata(new OAuthMetadata(authorizationEndpoint: 'http://127.0.0.1:9/oauth/authorize'));
        $request = $oauth->newAuthorizationRequest('https://app.example/cb');

        $this->assertStringStartsWith('http://127.0.0.1:9/oauth/authorize?', $request->url);
    }

    public function testTheRedirectIsReadAsTheVectorsSay(): void
    {
        $callbacks = self::vectors()['callbacks'];
        $failures  = ['state' => OAuthException::STATE_MISMATCH, 'issuer' => OAuthException::ISSUER_MISMATCH, 'code' => OAuthException::MISSING_CODE];

        foreach ($callbacks['cases'] as $case) {
            try {
                $code = OAuth::parseCallback($case['url'], $callbacks['state'], $callbacks['issuer']);

                $this->assertSame($case['code'] ?? null, $code, $case['name']);
            } catch (OAuthException $e) {
                $this->assertArrayNotHasKey('code', $case, $case['name']);
                $this->assertSame($case['error'] ?? $failures[$case['failure']], $e->errorCode, $case['name']);
                $this->assertSame($case['description'] ?? $e->description, $e->description, $case['name']);
                $this->assertSame(0, $e->status);
            }
        }
    }

    public function testTheValuesOfARedirectAreDecodedAndTheNamesAreKeptAsTheyAre(): void
    {
        $url = 'my.app:/cb?error=server_error&error_description=a+b%20c%26d&state=s&iss=https%3A%2F%2Fi.example&error=ignored#frag';

        try {
            OAuth::parseCallback($url, 's', 'https://i.example');
            $this->fail('the server refused');
        } catch (OAuthException $e) {
            $this->assertSame('server_error', $e->errorCode);
            $this->assertSame('a b c&d', $e->description);
        }
    }

    public function testACallbackThatIsNotAnAbsoluteAddressIsAnInvalidArgumentNotAStateMismatch(): void
    {
        foreach (['', ' ', '/cb?code=abc&state=s-1', 'cb?code=abc&state=s-1', '?code=abc&state=s-1', 'code=abc&state=s-1'] as $url) {
            try {
                OAuth::parseCallback($url, 's-1', 'https://api.example.test');
                $this->fail('"' . $url . '" is not an address');
            } catch (InvalidArgumentException $e) {
                $this->assertNotInstanceOf(OAuthException::class, $e);
            }
        }
    }

    public function testACallbackNeedsTheStateAndTheIssuerToCompareWith(): void
    {
        foreach ([['', 'https://api.example'], ['s', '']] as [$state, $issuer]) {
            try {
                OAuth::parseCallback('https://a.example/cb?code=x&state=s', $state, $issuer);
                $this->fail('nothing to compare with');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAPublicAppExchangesTheCodeWithItsClientIdAndTheVerifierAndNoSecret(): void
    {
        $http   = new StubHttpClient(self::json(200, self::GOOD_TOKEN));
        $before = time();
        $set    = self::oauth($http)->exchange('c1', 'https://app.example/cb', self::verifier(), 'https://api.traderspost.io/');
        $sent   = $http->requests[0];

        $this->assertSame([
            'grant_type'    => 'authorization_code',
            'code'          => 'c1',
            'redirect_uri'  => 'https://app.example/cb',
            'code_verifier' => self::verifier(),
            'resource'      => 'https://api.traderspost.io/',
            'client_id'     => 'app-1',
        ], self::form($sent));
        $this->assertFalse($sent->hasHeader('Authorization'));
        $this->assertSame('POST', $sent->getMethod());
        $this->assertSame('/oauth/token', $sent->getUri()->getPath());
        $this->assertSame('application/x-www-form-urlencoded', $sent->getHeaderLine('Content-Type'));
        $this->assertSame('application/json', $sent->getHeaderLine('Accept'));
        $this->assertSame('traderspost-php/' . Client::VERSION, $sent->getHeaderLine('User-Agent'));
        $this->assertSame('a1', $set->accessToken);
        $this->assertSame('r2', $set->refreshToken);
        $this->assertSame('Bearer', $set->tokenType);
        $this->assertSame(['read:account', 'read:trading'], $set->scopes);
        $this->assertNotNull($set->expiresAt);
        $this->assertGreaterThanOrEqual($before + 3600, $set->expiresAt->getTimestamp());
        $this->assertFalse($set->expired());
        $this->assertTrue($set->expired(7200));
    }

    public function testAConfidentialAppSendsItsSecretInTheBodyOrAsBasicNeverBoth(): void
    {
        $http = new StubHttpClient(self::json(200, self::GOOD_TOKEN), self::json(200, self::GOOD_TOKEN));

        self::oauth($http, 'app 1', 's:3cret')->exchange('c', 'https://a/cb', self::verifier());
        $post = $http->requests[0];

        $this->assertSame('s:3cret', self::form($post)['client_secret']);
        $this->assertSame('app 1', self::form($post)['client_id']);
        $this->assertFalse($post->hasHeader('Authorization'));

        self::oauth($http, 'app 1', 's:3cret', ClientAuthMethod::CLIENT_SECRET_BASIC)->exchange('c', 'https://a/cb', self::verifier());
        $basic = $http->requests[1];

        $this->assertSame('Basic ' . base64_encode('app+1:s%3A3cret'), $basic->getHeaderLine('Authorization'));
        $this->assertArrayNotHasKey('client_secret', self::form($basic));
        $this->assertArrayNotHasKey('client_id', self::form($basic));
    }

    public function testARefreshKeepsTheOldRefreshTokenWhenTheAnswerHasNoNewOneAndCanAskForFewerScopes(): void
    {
        $http = new StubHttpClient(self::json(200, '{"access_token":"a9","token_type":"Bearer","expires_in":60,"scope":"read:account"}'));
        $set  = self::oauth($http)->refresh('r1', [Scope::READ_ACCOUNT]);

        $this->assertSame(['grant_type' => 'refresh_token', 'refresh_token' => 'r1', 'scope' => 'read:account', 'client_id' => 'app-1'], self::form($http->requests[0]));
        $this->assertSame('a9', $set->accessToken);
        $this->assertSame('r1', $set->refreshToken);
    }

    public function testAnErrorOfTheTokenEndpointIsAnOAuthExceptionWithTheStatusTheChallengeAndTheWait(): void
    {
        $http = new StubHttpClient(self::json(429, '{"error":"temporarily_unavailable","error_description":"Too many requests."}', ['Retry-After' => '7', 'WWW-Authenticate' => 'Basic realm="oauth"']));

        try {
            self::oauth($http)->refresh('r1');
            $this->fail('the server refused');
        } catch (OAuthException $e) {
            $this->assertInstanceOf(TradersPostException::class, $e);
            $this->assertSame('temporarily_unavailable', $e->errorCode);
            $this->assertSame('Too many requests.', $e->description);
            $this->assertSame(429, $e->status);
            $this->assertSame(7.0, $e->retryAfter);
            $this->assertSame('Basic realm="oauth"', $e->challenge);
            $this->assertStringContainsString('temporarily_unavailable', $e->getMessage());
            $this->assertStringNotContainsString('r1', $e->getMessage());
        }
    }

    public function testAnAnswerThatIsNotOAuthIsABadResponse(): void
    {
        $cases = [
            'a 500 with an html page'  => [500, '<html><body>Internal Server Error</body></html>', 'discover'],
            'a 200 that is not json'   => [200, 'not json', 'discover'],
            'a 200 with a string'      => [200, '"a string"', 'discover'],
            'a 200 with an array'      => [200, '[]', 'discover'],
            'a 200 with a list'        => [200, '[1,2]', 'refresh'],
            'a token answer with none' => [200, '{"token_type":"Bearer"}', 'refresh'],
            'a 200 over the cap'       => [200, '{"access_token":"' . str_repeat('a', 1048576) . '"}', 'refresh'],
            'a 500 over the cap'       => [500, '{"error":"server_error","error_description":"' . str_repeat('a', 1048576) . '"}', 'refresh'],
        ];

        foreach ($cases as $name => [$status, $body, $call]) {
            $http  = new StubHttpClient(new Response($status, [], $body));
            $oauth = self::oauth($http);

            try {
                $call === 'discover' ? $oauth->discover() : $oauth->refresh('r1');
                $this->fail($name . ': not an OAuth answer');
            } catch (OAuthException $e) {
                $this->assertSame(OAuthException::BAD_RESPONSE, $e->errorCode, $name);
                $this->assertSame($status, $e->status, $name);
            }
        }
    }

    public function testARedirectIsABadResponseAndIsNotFollowed(): void
    {
        $http = new StubHttpClient(new Response(307, ['Location' => 'https://elsewhere.example/oauth/token']));

        try {
            self::oauth($http, 'app-1', 'secret')->refresh('r1');
            $this->fail('a redirect is not an answer');
        } catch (OAuthException $e) {
            $this->assertSame(OAuthException::BAD_RESPONSE, $e->errorCode);
            $this->assertSame(307, $e->status);
            $this->assertCount(1, $http->requests);
        }
    }

    public function testAGuzzleClientIsToldToFollowNoRedirect(): void
    {
        $mock  = new MockHandler([new Response(307, ['Location' => 'https://elsewhere.example/oauth/token']), new Response(200, [], self::GOOD_TOKEN)]);
        $guzzle = new GuzzleClient(['handler' => HandlerStack::create($mock)]);

        try {
            (new OAuth('https://api.example', 'app-1', 'secret', httpClient: $guzzle))->refresh('r1');
            $this->fail('a redirect is not an answer');
        } catch (OAuthException $e) {
            $this->assertSame(307, $e->status);
            $this->assertCount(1, $mock, 'the second answer was never asked for: the redirect was not followed');
        }
    }

    public function testAnAnswerIsReadUpToOneMebibyteOnly(): void
    {
        $http = new StubHttpClient(new Response(200, [], '{"issuer":"' . str_repeat('a', 1048576) . '"}'));

        try {
            self::oauth($http)->discover();
            $this->fail('an answer over the cap');
        } catch (OAuthException $e) {
            $this->assertSame(OAuthException::BAD_RESPONSE, $e->errorCode);
        }
    }

    public function testAConnectionFailureIsTheSdksExceptionNotAnOAuthException(): void
    {
        $request = new Request('GET', 'https://api.example');
        $http    = new StubHttpClient(new ConnectException('Connection refused', $request), new ConnectException('cURL error 28: Operation timed out', $request, null, ['errno' => 28]));
        $oauth   = self::oauth($http);

        try {
            $oauth->discover();
            $this->fail('no answer');
        } catch (ConnectionException $e) {
            $this->assertNotInstanceOf(OAuthException::class, $e);
            $this->assertNull($e->getPrevious(), 'the transport exception carries the request, whose body holds the secret');
        }

        $this->expectException(TimeoutException::class);

        $oauth->discover();
    }

    public function testTheArgumentsOfAnExchangeAndARefreshAreCheckedBeforeAnythingIsSent(): void
    {
        $http  = new StubHttpClient();
        $oauth = self::oauth($http);
        $calls = [
            'no code'        => static fn () => $oauth->exchange('', 'https://a/cb', self::verifier()),
            'no redirect'    => static fn () => $oauth->exchange('c', '', self::verifier()),
            'short verifier' => static fn () => $oauth->exchange('c', 'https://a/cb', 'short'),
            'bad character'  => static fn () => $oauth->exchange('c', 'https://a/cb', str_repeat('a', 42) . '!'),
            'a newline'      => static fn () => $oauth->exchange('c', 'https://a/cb', self::verifier() . "\n"),
            'no refresh'     => static fn () => $oauth->refresh(''),
        ];

        foreach ($calls as $name => $call) {
            try {
                $call();
                $this->fail($name);
            } catch (InvalidArgumentException $e) {
                $this->assertNotInstanceOf(OAuthException::class, $e, $name);
            }
        }

        $this->assertSame([], $http->requests, 'nothing was sent');
    }

    public function testTheConfigurationIsCheckedWhenTheHelpersAreMade(): void
    {
        $bad = [
            'a base that is no address' => static fn () => new OAuth('api.example', 'a'),
            'a base with another scheme' => static fn () => new OAuth('ftp://api.example', 'a'),
            'basic without a secret'    => static fn () => new OAuth(clientId: 'a', clientAuth: ClientAuthMethod::CLIENT_SECRET_BASIC),
            'post without a secret'     => static fn () => new OAuth(clientId: 'a', clientAuth: ClientAuthMethod::CLIENT_SECRET_POST),
            'a timeout of nothing'      => static fn () => new OAuth(clientId: 'a', timeout: 0),
        ];

        foreach ($bad as $name => $make) {
            try {
                $make();
                $this->fail($name);
            } catch (ConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }

        $http = new StubHttpClient(self::json(200, self::GOOD_TOKEN));

        self::oauth($http, 'a', 's')->refresh('r');

        $this->assertSame('s', self::form($http->requests[0])['client_secret'], 'a secret means client_secret_post');
    }

    public function testDiscoveryAndRegistrationReadAndSendWhatTheStandardsSay(): void
    {
        $meta = '{"issuer":"https://api.example","authorization_endpoint":"https://app.example/oauth/authorize","token_endpoint":"https://api.example/oauth/token","registration_endpoint":"https://api.example/oauth/register","scopes_supported":["read:account"],"authorization_response_iss_parameter_supported":true,"client_id_metadata_document_supported":true}';
        $http = new StubHttpClient(
            self::json(200, $meta),
            self::json(201, '{"client_id":"new-1","client_secret":"s3","client_secret_expires_at":0,"redirect_uris":["https://app.example/cb"],"token_endpoint_auth_method":"client_secret_post"}'),
            self::json(201, '{}'),
        );
        $oauth    = self::oauth($http, '');
        $metadata = $oauth->discover();

        $this->assertSame('/.well-known/oauth-authorization-server', $http->requests[0]->getUri()->getPath());
        $this->assertFalse($http->requests[0]->hasHeader('Authorization'), 'discovery sent a bearer token');
        $this->assertSame('https://api.example', $metadata->issuer);
        $this->assertSame('https://app.example/oauth/authorize', $metadata->authorizationEndpoint);
        $this->assertTrue($metadata->authorizationResponseIssParameterSupported);
        $this->assertTrue($metadata->clientIdMetadataDocumentSupported);
        $this->assertSame(['read:account'], $metadata->scopesSupported);

        $registered = $oauth->register('My app', ['https://app.example/cb'], ClientAuthMethod::CLIENT_SECRET_POST);
        $sent       = $http->requests[1];

        $this->assertSame('new-1', $registered->clientId);
        $this->assertSame('s3', $registered->clientSecret);
        $this->assertStringNotContainsString('s3', (string) $registered);
        $this->assertStringNotContainsString('s3', print_r($registered, true));
        $this->assertStringNotContainsString('s3', var_export($registered->__debugInfo(), true));
        $this->assertSame('POST', $sent->getMethod());
        $this->assertSame('/oauth/register', $sent->getUri()->getPath());
        $this->assertSame('application/json', $sent->getHeaderLine('Content-Type'));
        $this->assertSame(['redirect_uris' => ['https://app.example/cb'], 'token_endpoint_auth_method' => 'client_secret_post', 'client_name' => 'My app'], json_decode((string) $sent->getBody(), true));

        try {
            $oauth->register(null, []);
            $this->fail('no redirect uri');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $oauth->register(null, ['https://app.example/cb'], ClientAuthMethod::CLIENT_SECRET_BASIC);
            $this->fail('basic is not registered');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $oauth->register(null, ['https://app.example/cb']);
            $this->fail('no client id');
        } catch (OAuthException $e) {
            $this->assertSame(OAuthException::BAD_RESPONSE, $e->errorCode);
        }
    }

    public function testTheProtectedResourceIsReadFromTheDefaultAddressOrTheOneAChallengeNames(): void
    {
        $body = '{"resource":"https://api.example/","authorization_servers":["https://api.example"],"bearer_methods_supported":["header"]}';
        $http = new StubHttpClient(self::json(200, $body), self::json(200, $body));
        $oauth = self::oauth($http);

        $meta = $oauth->protectedResource();

        $this->assertSame(['https://api.example'], $meta->authorizationServers);
        $this->assertSame('/.well-known/oauth-protected-resource', $http->requests[0]->getUri()->getPath());

        $named = OAuth::resourceMetadataUrl('Bearer realm="api", error="invalid_token", resource_metadata="https://api.example/custom"');

        $this->assertSame('https://api.example/custom', $named);

        $oauth->protectedResourceAt((string) $named);

        $this->assertSame('/custom', $http->requests[1]->getUri()->getPath());
        $this->assertNull(OAuth::resourceMetadataUrl('Bearer realm="api"'));
    }

    public function testAClientMetadataDocumentIsValidatedAndWrittenAsAPublicApp(): void
    {
        $document = new ClientMetadataDocument('https://app.example/oauth/client.json', 'My app', ['https://app.example/cb']);
        $decoded  = json_decode($document->toJson(), true);

        $this->assertSame('https://app.example/oauth/client.json', $decoded['client_id']);
        $this->assertSame('My app', $decoded['client_name']);
        $this->assertSame(['https://app.example/cb'], $decoded['redirect_uris']);
        $this->assertSame('none', $decoded['token_endpoint_auth_method']);
        $this->assertSame(['authorization_code', 'refresh_token'], $decoded['grant_types']);
        $this->assertSame(['code'], $decoded['response_types']);

        $this->assertSame('https://app.example/', json_decode((new ClientMetadataDocument('https://app.example/', 'x', ['https://a/cb']))->toJson(), true)['client_id'], 'the server accepts a path of just /');

        $bad = [
            'http'          => new ClientMetadataDocument('http://app.example/c.json', 'x', ['https://a/cb']),
            'no path'       => new ClientMetadataDocument('https://app.example', 'x', ['https://a/cb']),
            'a fragment'    => new ClientMetadataDocument('https://app.example/c.json#x', 'x', ['https://a/cb']),
            'no name'       => new ClientMetadataDocument('https://app.example/c.json', ' ', ['https://a/cb']),
            'no redirects'  => new ClientMetadataDocument('https://app.example/c.json', 'x', []),
            'too many'      => new ClientMetadataDocument('https://app.example/c.json', 'x', array_fill(0, 21, 'https://a/cb')),
        ];

        foreach ($bad as $name => $invalid) {
            try {
                $invalid->toJson();
                $this->fail($name);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheTokensAreNotInTheTextOfATokenSetOrTheOtherObjectsThatHoldSecrets(): void
    {
        $set     = new TokenSet('xyzzy-access', 'Bearer', 'xyzzy-refresh', ['read:account']);
        $oauth   = new OAuth(clientId: 'app', clientSecret: 'xyzzy-client');
        $request = $oauth->newAuthorizationRequest('https://app.example/cb', state: 's');

        foreach ([(string) $set, print_r($set, true), print_r($oauth, true), print_r($request, true)] as $text) {
            $this->assertStringNotContainsString('xyzzy', $text);
        }

        ob_start();
        var_dump($set, $oauth, $request);
        $dump = (string) ob_get_clean();

        $this->assertStringNotContainsString('xyzzy', $dump);
        $this->assertStringNotContainsString($request->codeVerifier, $dump);
    }

    public function testNoExceptionMessageHoldsASecret(): void
    {
        $http = new StubHttpClient(self::json(400, '{"error":"invalid_grant","error_description":"The code is not valid."}'), new ConnectException('Connection refused', new Request('POST', 'https://api.example/oauth/token')));
        $oauth = self::oauth($http, 'app-1', 'secret-client');

        foreach ([static fn () => $oauth->exchange('code-1', 'https://a/cb', self::verifier()), static fn () => $oauth->refresh('refresh-1')] as $call) {
            try {
                $call();
                $this->fail('refused');
            } catch (TradersPostException $e) {
                foreach (['secret-client', 'code-1', 'refresh-1', self::verifier()] as $secret) {
                    $this->assertStringNotContainsString($secret, $e->getMessage());
                }
            }
        }
    }

    public function testTheBasicHeaderIsTheOneOfTheVector(): void
    {
        $basic = self::vectors()['basic'];
        $http  = new StubHttpClient(self::json(200, self::GOOD_TOKEN));

        self::oauth($http, $basic['clientId'], $basic['clientSecret'], ClientAuthMethod::CLIENT_SECRET_BASIC)->refresh('r1');

        $this->assertSame($basic['authorization'], $http->requests[0]->getHeaderLine('Authorization'));
        $this->assertSame($basic['encoded'], base64_decode(substr($basic['authorization'], 6), true));
    }

    public function testASecretWithoutAMethodIsSentInTheBodyAsClientSecretPost(): void
    {
        $http = new StubHttpClient(self::json(200, self::GOOD_TOKEN));

        self::oauth($http, 'app-1', 's3')->exchange('c', 'https://a/cb', self::verifier());

        $this->assertSame('s3', self::form($http->requests[0])['client_secret']);
        $this->assertFalse($http->requests[0]->hasHeader('Authorization'));
    }

    public function testDiscoveryChecksThatTheIssuerIsExactlyTheAddressItWasReadFrom(): void
    {
        $answer = static fn (string $issuer): Response => self::json(200, '{"issuer":"' . $issuer . '","token_endpoint":"https://api.example/oauth/token"}');
        $http   = new StubHttpClient($answer('https://api.example'), $answer('https://api.example'), $answer('https://api.example/'), $answer('https://other.example'), self::json(200, '{"token_endpoint":"https://api.example/oauth/token"}'), $answer('https://api.example//'), $answer('https://API.example'));

        $this->assertSame('https://api.example', self::oauth($http)->discover()->issuer);
        $this->assertSame('https://api.example', (new OAuth('https://api.example/', 'a', httpClient: $http))->discover()->issuer, 'the slash of the base URL is not part of the address the SDK uses');

        foreach (['an issuer with a trailing slash', 'another issuer', 'no issuer', 'two slashes', 'another case'] as $name) {
            try {
                self::oauth($http)->discover();
                $this->fail($name);
            } catch (OAuthException $e) {
                $this->assertSame(OAuthException::BAD_RESPONSE, $e->errorCode, $name);
            }
        }
    }

    public function testNoErrorTextHoldsTheUserInformationOfAnAddress(): void
    {
        $http = new StubHttpClient(self::json(200, '{"issuer":"https://bob:hunter2@other.example:8443/x","token_endpoint":"https://api.example/oauth/token"}'));

        try {
            self::oauth($http)->discover();
            $this->fail('another issuer');
        } catch (OAuthException $e) {
            $this->assertStringNotContainsString('hunter2', $e->getMessage());
            $this->assertStringNotContainsString('bob', $e->getMessage());
        }

        $bad = [
            'a base'               => static fn () => new OAuth('https://bob:hunter2@api.example', 'a'),
            'a base with a user'   => static fn () => new OAuth('https://bob@api.example', 'a'),
            'a token endpoint'     => static fn () => new OAuth('https://api.example', 'a', tokenEndpoint: 'https://bob:hunter2@api.example/oauth/token'),
            'an issuer'            => static fn () => (new OAuth('https://api.example', 'a'))->withMetadata(new OAuthMetadata(issuer: 'https://bob:hunter2@api.example')),
        ];

        foreach ($bad as $name => $make) {
            try {
                $make();
                $this->fail($name);
            } catch (ConfigurationException $e) {
                $this->assertStringNotContainsString('hunter2', $e->getMessage(), $name);
                $this->assertStringNotContainsString('bob', $e->getMessage(), $name);
            }
        }

        try {
            (new OAuth('https://api.example', 'a'))->protectedResourceAt('https://bob:hunter2@api.example/.well-known/oauth-protected-resource');
            $this->fail('a call argument with user information');
        } catch (InvalidArgumentException $e) {
            $this->assertNotInstanceOf(ConfigurationException::class, $e);
            $this->assertStringNotContainsString('hunter2', $e->getMessage());
        }
    }

    public function testAnAddressWithAControlCharacterWhitespaceOrABackslashIsRefused(): void
    {
        $addresses = [
            'a backslash that hides a host' => 'http://evil.example\\@localhost/oauth/token',
            'a backslash in the path'       => 'https://api.example/oauth\\token',
            'a space'                       => 'https://api.example/oauth token',
            'a newline'                     => "https://api.example/oauth\nHost: evil.example",
            'a carriage return'             => "https://api.example/\r",
            'a tab'                         => "https://api.example/\t",
            'a NUL'                         => "https://api.example/\0",
            'a DEL'                         => "https://api.example/\x7f",
        ];

        foreach ($addresses as $name => $address) {
            foreach (['base' => static fn () => new OAuth($address, 'a'), 'endpoint' => static fn () => new OAuth('https://api.example', 'a', tokenEndpoint: $address)] as $where => $make) {
                try {
                    $make();
                    $this->fail($name . ' as ' . $where);
                } catch (ConfigurationException) {
                    $this->addToAssertionCount(1);
                }
            }

            try {
                (new OAuth('https://api.example', 'a'))->protectedResourceAt($address);
                $this->fail($name . ' as a call argument');
            } catch (InvalidArgumentException $e) {
                $this->assertNotInstanceOf(ConfigurationException::class, $e, $name);
            }
        }
    }

    public function testEveryAddressIsHttpsExceptForTheMachineYouAreOn(): void
    {
        $bad = [
            'a base over http'             => static fn () => new OAuth('http://api.example', 'a'),
            'a base over http and a port'  => static fn () => new OAuth('http://api.example:8080', 'a'),
            'a lookalike of localhost'     => static fn () => new OAuth('http://localhost.example', 'a'),
            'a subdomain of localhost'     => static fn () => new OAuth('http://app.localhost', 'a'),
            'a lookalike of a loopback ip' => static fn () => new OAuth('http://127.0.0.10', 'a'),
            'an authorization endpoint'    => static fn () => new OAuth('https://api.example', 'a', authorizationEndpoint: 'http://app.example/oauth/authorize'),
            'a token endpoint'             => static fn () => new OAuth('https://api.example', 'a', tokenEndpoint: 'http://api.example/oauth/token'),
            'a registration endpoint'      => static fn () => new OAuth('https://api.example', 'a', registrationEndpoint: 'ftp://api.example/oauth/register'),
            'metadata with an endpoint'    => static fn () => (new OAuth('https://api.example', 'a'))->withMetadata(new OAuthMetadata(tokenEndpoint: 'http://api.example/oauth/token')),
            'metadata with an issuer'      => static fn () => (new OAuth('https://api.example', 'a'))->withMetadata(new OAuthMetadata(issuer: 'http://api.example')),
        ];

        foreach ($bad as $name => $make) {
            $http = new StubHttpClient();

            try {
                $make();
                $this->fail($name);
            } catch (ConfigurationException) {
                $this->assertSame([], $http->requests, $name);
            }
        }

        try {
            (new OAuth('https://api.example', 'a'))->protectedResourceAt('http://api.example/.well-known/oauth-protected-resource');
            $this->fail('a call argument over http');
        } catch (InvalidArgumentException $e) {
            $this->assertNotInstanceOf(ConfigurationException::class, $e);
        }

        foreach (['http://localhost', 'http://localhost:8089', 'http://LOCALHOST', 'http://127.0.0.1:8089', 'http://[::1]:8089', 'https://api.example'] as $base) {
            $oauth = new OAuth($base, 'a');
            $meta  = new OAuthMetadata(issuer: $base, authorizationEndpoint: $base . '/oauth/authorize', tokenEndpoint: $base . '/oauth/token');

            $this->assertStringStartsWith($base . '/oauth/authorize?', $oauth->withMetadata($meta)->newAuthorizationRequest('https://app.example/cb')->url);
        }
    }

    public function testAHostileLifetimeIsClampedAndNeverWrapsOrFails(): void
    {
        $cases = [
            'a float of 1e30'    => ['1e30', 315360000],
            'the largest int'    => ['9223372036854775807', 315360000],
            'a numeric string'   => ['"3600"', 3600],
            'a float'            => ['3600.9', 3600],
            'zero'               => ['0', 0],
            'a negative number'  => ['-5', 0],
            'a negative float'   => ['-1e30', 0],
            'a negative string'  => ['"-5"', 0],
            'text'               => ['"soon"', null],
            'a string of NaN'    => ['"NaN"', null],
            'null'               => ['null', null],
            'an array'           => ['[3600]', null],
            'a boolean'          => ['true', null],
        ];

        foreach ($cases as $name => [$json, $seconds]) {
            $http = new StubHttpClient(self::json(200, '{"access_token":"a1","expires_in":' . $json . '}'));
            $now  = time();
            $set  = self::oauth($http)->refresh('r1');

            if ($seconds === null) {
                $this->assertNull($set->expiresAt, $name);
                $this->assertFalse($set->expired(), $name);

                continue;
            }

            $this->assertNotNull($set->expiresAt, $name);
            $this->assertEqualsWithDelta($now + $seconds, $set->expiresAt->getTimestamp(), 3, $name);

            if ($seconds === 0) {
                $this->assertTrue($set->expired(), $name . ': a lifetime that is over means expired now, not never');
            }
        }
    }

    public function testASecondaryFieldOfTheWrongTypeNeverLosesTheTokens(): void
    {
        $http = new StubHttpClient(
            self::json(200, '{"access_token":"a1","expires_in":"3600","scope":null,"token_type":null,"refresh_token":null}'),
            self::json(200, '{"access_token":"a2","expires_in":{"a":1},"scope":["read:account"],"token_type":7,"refresh_token":12}'),
            self::json(200, '{"access_token":"a3","token_type":"bearer"}'),
        );
        $oauth = self::oauth($http);
        $first = $oauth->refresh('r1');

        $this->assertSame('a1', $first->accessToken);
        $this->assertSame('Bearer', $first->tokenType);
        $this->assertSame([], $first->scopes);
        $this->assertSame('r1', $first->refreshToken, 'the old refresh token stays valid');
        $this->assertNotNull($first->expiresAt);

        $second = $oauth->refresh('r1');

        $this->assertSame('a2', $second->accessToken);
        $this->assertNull($second->expiresAt);
        $this->assertSame('r1', $second->refreshToken);
        $this->assertSame('a3', $oauth->refresh('r1')->accessToken, 'bearer in lower case is bearer');

        $empty = new StubHttpClient(self::json(200, '{"access_token":"a4","token_type":""}'));

        $this->assertSame('Bearer', self::oauth($empty)->refresh('r1')->tokenType, 'an empty token_type is absent');
    }

    public function testATokenThatIsNotABearerTokenIsABadResponse(): void
    {
        $http = new StubHttpClient(self::json(200, '{"access_token":"a1","token_type":"mac"}'), self::json(200, '{"access_token":"","token_type":"Bearer"}'));

        foreach (['mac', 'an empty access token'] as $name) {
            try {
                self::oauth($http)->refresh('r1');
                $this->fail($name);
            } catch (OAuthException $e) {
                $this->assertSame(OAuthException::BAD_RESPONSE, $e->errorCode, $name);
                $this->assertSame(200, $e->status, $name);
            }
        }
    }

    public function testTheWaitOfARetryAfterIsReadAsSecondsOrADateAndClamped(): void
    {
        $date  = static fn (int $seconds): string => gmdate('D, d M Y H:i:s', time() + $seconds) . ' GMT';
        $cases = [
            'delta-seconds'  => ['7', 7.0, 0],
            'a huge number'  => ['99999999999999999999999999', 315360000.0, 0],
            'a date'         => [$date(120), 120.0, 3],
            'a date past'    => [$date(-120), 0.0, 0],
            'a far date'     => ['Fri, 31 Dec 9999 23:59:59 GMT', 315360000.0, 0],
            'a negative'     => ['-5', null, 0],
            'text'           => ['soon', null, 0],
            'nothing'        => ['', null, 0],
        ];

        foreach ($cases as $name => [$header, $expected, $delta]) {
            $http = new StubHttpClient(new Response(429, $header === '' ? [] : ['Retry-After' => $header], '{"error":"temporarily_unavailable"}'));

            try {
                self::oauth($http)->refresh('r1');
                $this->fail($name);
            } catch (OAuthException $e) {
                $expected === null ? $this->assertNull($e->retryAfter, $name) : $this->assertEqualsWithDelta($expected, $e->retryAfter, $delta, $name);
            }
        }
    }

    public function testAnOAuthErrorIsRetryableOnA429Only(): void
    {
        foreach ([429 => true, 503 => false, 500 => false, 400 => false, 401 => false] as $status => $retryable) {
            $http = new StubHttpClient(self::json($status, '{"error":"temporarily_unavailable"}', ['Retry-After' => '1']));

            try {
                self::oauth($http)->refresh('r1');
                $this->fail((string) $status);
            } catch (OAuthException $e) {
                $this->assertSame($retryable, $e->isRetryable(), 'HTTP ' . $status);
            }
        }

        $this->assertFalse((new OAuthException(OAuthException::STATE_MISMATCH))->isRetryable());
    }

    public function testAnAuthorizationRequestNeedsAClientIdAndARedirectUri(): void
    {
        foreach ([[new OAuth(clientId: ''), 'https://app.example/cb'], [new OAuth(clientId: 'app-1'), '']] as [$oauth, $redirect]) {
            try {
                $oauth->newAuthorizationRequest($redirect);
                $this->fail('refused');
            } catch (InvalidArgumentException $e) {
                $this->assertNotInstanceOf(OAuthException::class, $e);
            }
        }
    }

    public function testRegisteringWithBasicIsRefusedBeforeAnythingIsSent(): void
    {
        $http = new StubHttpClient();

        try {
            self::oauth($http)->register('x', ['https://app.example/cb'], ClientAuthMethod::CLIENT_SECRET_BASIC);
            $this->fail('basic is not registered');
        } catch (InvalidArgumentException $e) {
            $this->assertNotInstanceOf(OAuthException::class, $e);
            $this->assertSame([], $http->requests);
        }
    }

    public function testAClientMetadataDocumentLeavesOutEmptyTextAndRefusesAnyFragmentMark(): void
    {
        $decoded = json_decode((new ClientMetadataDocument('https://app.example/c.json', 'My app', ['https://a/cb'], '', ''))->toJson(), true);

        $this->assertArrayNotHasKey('client_uri', $decoded);
        $this->assertArrayNotHasKey('logo_uri', $decoded);

        $decoded = json_decode((new ClientMetadataDocument('https://app.example/c.json', 'My app', ['https://a/cb'], 'https://app.example', 'https://app.example/logo.png'))->toJson(), true);

        $this->assertSame('https://app.example', $decoded['client_uri']);
        $this->assertSame('https://app.example/logo.png', $decoded['logo_uri']);

        foreach (['https://app.example/c.json#', 'https://app.example/c.json#x', 'https://app.example/a#b/c.json', 'https://app.example/c.json?x=#'] as $clientId) {
            try {
                (new ClientMetadataDocument($clientId, 'x', ['https://a/cb']))->toJson();
                $this->fail($clientId);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @return iterable<string, array{string, \Closure(OAuth): mixed}> what each call that issues a token answers, and the call */
    public static function callsThatIssueAToken(): iterable
    {
        $tokens = '{"access_token":"new","refresh_token":"rotated"}';

        yield 'refresh' => [$tokens, static fn (OAuth $o): ?string => $o->refresh('old')->refreshToken];
        yield 'exchange' => [$tokens, static fn (OAuth $o): ?string => $o->exchange('code', 'https://app.example/cb', str_repeat('v', 43))->refreshToken];
        yield 'register' => ['{"client_id":"rotated"}', static fn (OAuth $o): string => $o->register('app', ['https://app.example/cb'])->clientId];
    }

    /** @param \Closure(OAuth): mixed $call */
    #[DataProvider('callsThatIssueAToken')]
    public function testAnAnswerReceivedInFullAfterTheTimeoutIsKept(string $body, \Closure $call): void
    {
        // the client overran: by the time it answers the deadline has passed, and the whole answer is in its hands
        $oauth = new OAuth('https://api.example', 'app-1', httpClient: new StubHttpClient(self::json($body[2] === 'c' ? 201 : 200, $body)), timeout: 0.000001);

        $this->assertSame('rotated', $call($oauth));
    }

    public function testARefreshTokenIsNeverSentTwiceByAKeptConnectionThatDies(): void
    {
        $process = proc_open([PHP_BINARY, __DIR__ . '/Support/reuse-server.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);

        try {
            $oauth = new OAuth('http://127.0.0.1:' . (int) trim((string) fgets($pipes[1])), 'app-1', timeout: 5.0);

            $this->assertSame('seen-1', $oauth->refresh('one')->refreshToken);
            $this->assertSame('seen-2', $oauth->refresh('two')->refreshToken, 'the server received it once');
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
    }

    /** @return iterable<string, array{string, string, bool}> how the answer says where it ends, what follows it, and whether it holds a whole JSON object */
    public static function connectionsThatBreakAfterTheAnswer(): iterable
    {
        $ends = [
            'no last chunk' => ['chunked', 'close'],
            'closed before the length' => ['length', 'close'],
            'reset before the length' => ['length', 'reset'],
            'stalled before the length' => ['length', 'stall'],
        ];

        foreach ($ends as $name => [$framing, $end]) {
            yield "$name, whole" => [$framing, $end, true];
            yield "$name, cut inside the JSON" => [$framing, $end, false];
        }
    }

    #[DataProvider('connectionsThatBreakAfterTheAnswer')]
    public function testAWholeTokenAnswerIsKeptWhenTheConnectionThenBreaks(string $framing, string $end, bool $whole): void
    {
        $calls = [
            'refresh' => [200, static fn (OAuth $o) => $o->refresh('r1')->refreshToken],
            'exchange' => [200, static fn (OAuth $o) => $o->exchange('code', 'https://app.example/cb', str_repeat('v', 43))->refreshToken],
            'register' => [201, static fn (OAuth $o) => $o->register('app', ['https://app.example/cb'])->clientId],
        ];

        foreach ($calls as $name => [$status, $call]) {
            $body = '{"access_token":"new","refresh_token":"rotated","client_id":"rotated","redirect_uris":["https://app.example/cb"]}';
            $body = $whole ? $body : substr($body, 0, -1);
            $answer = "HTTP/1.1 $status OK\r\nContent-Type: application/json\r\n" . ($framing === 'chunked'
                ? "Transfer-Encoding: chunked\r\n\r\n" . dechex(strlen($body)) . "\r\n" . $body . "\r\n"
                : 'Content-Length: ' . (strlen($body) + 50) . "\r\n\r\n" . $body);
            $process = proc_open([PHP_BINARY, __DIR__ . '/Support/raw-server.php', base64_encode($answer), $end], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($process);

            try {
                $oauth = new OAuth('http://127.0.0.1:' . (int) trim((string) fgets($pipes[1])), 'app-1', timeout: $end === 'stall' ? 0.2 : 5.0);

                if ($whole) {
                    $this->assertSame('rotated', $call($oauth), $name);
                    continue;
                }

                try {
                    $call($oauth);
                    $this->fail($name . ': a cut answer is not a whole one');
                } catch (ConnectionException | TimeoutException) {
                }
            } finally {
                proc_terminate($process);
                proc_close($process);
            }
        }
    }

    public function testAPlainErrorOfAGivenClientIsWrappedWithItsClassAndWordsAlone(): void
    {
        $http = new class () implements \Psr\Http\Client\ClientInterface {
            public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                throw new \RuntimeException('could not send ' . $request->getBody());
            }
        };
        $oauth = new OAuth('https://api.example', 'app-1', 'HIDEME-client', httpClient: $http);
        $calls = [
            static fn () => $oauth->refresh('HIDEME-refresh'),
            static fn () => $oauth->exchange('HIDEME-code', 'https://app.example/cb', str_repeat('HIDEMEverifier', 4)),
            static fn () => $oauth->register('app', ['https://app.example/cb']),
        ];

        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('should fail');
            } catch (ConnectionException $e) {
                $this->assertSame(\RuntimeException::class, $e->getPrevious()?->class);
                $this->assertStringContainsString('could not send', $e->getMessage());
                $this->assertStringNotContainsString('HIDEME', $e->getMessage() . $e->getPrevious()->getMessage());
            }
        }

        // a read is left as it was
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('could not send');
        $oauth->discover();
    }

    public function testNoErrorOfAGivenClientQuotesASecretOfTheRequestInEitherForm(): void
    {
        foreach ([false, true] as $psr) {
            $http = new class ($psr) implements \Psr\Http\Client\ClientInterface {
                public function __construct(private readonly bool $psr)
                {
                }

                public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
                {
                    // the whole body, then one value as it is encoded there
                    preg_match('/refresh_token=([^&]+)/', (string) $request->getBody(), $token);
                    $words = 'could not send ' . $request->getBody() . ' (at ' . $token[1] . ')';

                    throw $this->psr
                        ? new \GuzzleHttp\Exception\ConnectException($words, $request)
                        : new \RuntimeException($words);
                }
            };

            try {
                (new OAuth('https://api.example', 'app-1', 'HIDEME/client+1', httpClient: $http))->refresh('HIDEME/refresh+1');
                $this->fail('should fail');
            } catch (ConnectionException $e) {
                $said = $e->getMessage() . $e->getPrevious()?->getMessage();
                $this->assertStringContainsString('could not send', $said);
                $this->assertStringNotContainsString('HIDEME', $said, $psr ? 'a client error' : 'a plain error');
            }
        }
    }

    public function testAnAnswerThatArrivedWholeAsTheDeadlinePassedIsKept(): void
    {
        $body   = '{"access_token":"new"}';
        $sent   = false;
        $stream = FnStream::decorate(Utils::streamFor(''), [
            'read' => static function () use (&$sent, $body): string {
                if ($sent) {
                    return '';
                }

                usleep(30_000); // past the deadline below: the whole answer is in this one read
                $sent = true;

                return $body;
            },
            'eof'         => static fn (): bool => false,
            'getMetadata' => static fn (): mixed => null,
        ]);
        $read = new \ReflectionMethod(OAuth::class, 'read');

        $this->assertSame($body, $read->invoke(null, $stream, hrtime(true) + 20_000_000, strlen($body)));
    }

    public function testAnAnswerWithItsWholeLengthIsKeptThoughTheServerKeepsTheConnectionOpen(): void
    {
        $body = '{"access_token":"new","refresh_token":"rotated"}';
        [$server, $client] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fwrite($server, $body); // and the other end stays open
        $response = new Response(200, ['Content-Length' => (string) strlen($body)], Utils::streamFor($client));
        $oauth    = new OAuth('https://api.example', 'app-1', httpClient: new StubHttpClient($response), timeout: 0.1);

        $this->assertSame('rotated', $oauth->refresh('old')->refreshToken);
        fclose($server);
    }

    public function testAnAnswerThatDripsPastTheTimeoutIsATimeoutNotAnOAuthError(): void
    {
        $drip = FnStream::decorate(Utils::streamFor(''), [
            'read' => static function (int $length): string {
                usleep(15000);

                return 'x';
            },
            'eof'  => static fn (): bool => false,
        ]);
        $oauth = new OAuth('https://api.example', 'a', httpClient: new StubHttpClient(new Response(200, [], $drip)), timeout: 0.1);
        $start = hrtime(true);

        try {
            $oauth->discover();
            $this->fail('the answer never ends');
        } catch (TimeoutException $e) {
            $this->assertNotInstanceOf(OAuthException::class, $e);
            $this->assertLessThan(1.5, (hrtime(true) - $start) / 1e9);
        }
    }

    public function testAnAnswerOnASocketThatStallsEndsAtTheDeadlineNotAfterTheStreamsOwnTimeout(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        $this->assertIsArray($pair);

        stream_set_timeout($pair[0], 30);
        fwrite($pair[1], '{"issuer":');

        $oauth = new OAuth('https://api.example', 'a', httpClient: new StubHttpClient(new Response(200, [], Utils::streamFor($pair[0]))), timeout: 0.2);
        $start = hrtime(true);

        try {
            $oauth->discover();
            $this->fail('the body stalls');
        } catch (TimeoutException) {
            $this->assertLessThan(5.0, (hrtime(true) - $start) / 1e9, 'a read of 30 seconds was cut at the deadline');
        } finally {
            fclose($pair[1]);
        }
    }

    public function testNothingThatPrintsOrSerializesATypeThatHoldsASecretShowsIt(): void
    {
        $secrets = ['xyzzy-access', 'xyzzy-refresh', 'xyzzy-client', 'xyzzy-verifier', 'xyzzy-regsecret'];
        $objects = [
            'TokenSet'             => new TokenSet('xyzzy-access', 'Bearer', 'xyzzy-refresh', ['read:account']),
            'RegisteredClient'     => new RegisteredClient('app', 'xyzzy-regsecret', 1, 0, 'My app', ['https://a/cb']),
            'AuthorizationRequest' => new AuthorizationRequest('https://api.example/authorize?x=1', 's', 'xyzzy-verifier'),
            'OAuth'                => new OAuth('https://api.example', 'app', 'xyzzy-client'),
            'OAuthException'       => new OAuthException('invalid_grant', 'no', 400),
        ];

        foreach ($objects as $name => $object) {
            ob_start();
            var_dump($object);
            $texts = [print_r($object, true), ob_get_clean(), $object instanceof \Stringable ? (string) $object : '', $object instanceof \JsonSerializable ? json_encode($object, JSON_THROW_ON_ERROR) : '', json_encode($object, JSON_PARTIAL_OUTPUT_ON_ERROR) ?: ''];

            foreach ($texts as $text) {
                foreach ($secrets as $secret) {
                    $this->assertStringNotContainsString($secret, (string) $text, $name);
                }
            }

            if (! $object instanceof \Throwable) {
                try {
                    serialize($object);
                    $this->fail($name . ' was serialized');
                } catch (\LogicException $e) {
                    foreach ($secrets as $secret) {
                        $this->assertStringNotContainsString($secret, $e->getMessage());
                    }
                }
            }
        }

        $this->assertSame('xyzzy-verifier', $objects['AuthorizationRequest']->codeVerifier, 'the property stays readable');
    }

    public function testATraceOfAnExceptionHoldsNoSecretArgument(): void
    {
        if (PHP_VERSION_ID < 80200) {
            $this->markTestSkipped('#[\SensitiveParameter] exists from PHP 8.2: PHP 8.1 puts the arguments in the trace, so keep zend.exception_ignore_args=1 (the production default) there.');
        }

        ini_set('zend.exception_ignore_args', '0');

        $verifier = self::verifier();
        $secrets  = ['xyzzy-code', 'xyzzy-client', 'xyzzy-refresh', $verifier, 'xyzzy-callback-code', 'xyzzy-state'];
        $http     = new StubHttpClient(new ConnectException('Connection refused', new Request('POST', 'https://api.example/oauth/token')), new ConnectException('Connection refused', new Request('POST', 'https://api.example/oauth/token')), self::json(500, 'oops'));
        $oauth    = new OAuth('https://api.example', 'app-1', 'xyzzy-client', ClientAuthMethod::CLIENT_SECRET_BASIC, $http);
        $calls    = [
            'exchange' => static fn () => $oauth->exchange('xyzzy-code', 'https://a/cb', $verifier),
            'refresh'  => static fn () => $oauth->refresh('xyzzy-refresh'),
            'refused'  => static fn () => $oauth->refresh('xyzzy-refresh'),
            'callback' => static fn () => OAuth::parseCallback('https://a/cb?code=xyzzy-callback-code&state=other', 'xyzzy-state', 'https://api.example'),
        ];

        foreach ($calls as $name => $call) {
            try {
                $call();
                $this->fail($name);
            } catch (\Throwable $e) {
                $trace = print_r(array_map(static fn (array $frame): array => $frame['args'] ?? [], $e->getTrace()), true);

                $this->assertStringContainsString('Array', $trace);

                foreach ($secrets as $secret) {
                    $this->assertStringNotContainsString($secret, $trace, $name . ': ' . $secret);
                }

                if ($name === 'exchange') {
                    $this->assertStringContainsString('https://a/cb', $trace, 'the trace does carry the arguments that are not secret, so this test can fail');
                }
            }
        }
    }

    public function testARepeatedStateIssuerOrCodeIsRefusedButARepeatedErrorIsItsFirstValue(): void
    {
        $iss = 'https%3A%2F%2Fi.example';
        $cases = [
            'state' => ['https://a/cb?code=c&state=s&state=s&iss=' . $iss, OAuthException::STATE_MISMATCH],
            'iss'   => ['https://a/cb?code=c&state=s&iss=' . $iss . '&iss=' . $iss, OAuthException::ISSUER_MISMATCH],
            'code'  => ['https://a/cb?code=c&code=c&state=s&iss=' . $iss, OAuthException::MISSING_CODE],
        ];

        foreach ($cases as $name => [$url, $code]) {
            try {
                OAuth::parseCallback($url, 's', 'https://i.example');
                $this->fail($name);
            } catch (OAuthException $e) {
                $this->assertSame($code, $e->errorCode, $name);
            }
        }

        try {
            OAuth::parseCallback('https://a/cb?error=access_denied&error=other&state=s&iss=' . $iss, 's', 'https://i.example');
            $this->fail('the person said no');
        } catch (OAuthException $e) {
            $this->assertSame('access_denied', $e->errorCode);
        }

        try {
            OAuth::parseCallback('https://a/cb?error=access_denied&code=c&code=c&state=s&iss=' . $iss, 's', 'https://i.example');
            $this->fail('the person said no');
        } catch (OAuthException $e) {
            $this->assertSame('access_denied', $e->errorCode, 'the error comes before the code');
        }
    }

    public function testAnInvalidPercentEscapeInARedirectNeverHidesTheRefusalOfThePerson(): void
    {
        try {
            OAuth::parseCallback('com.example.app:oauth2?error=access_denied&error_description=%zz%&state=s&iss=https%3A%2F%2Fi.example', 's', 'https://i.example');
            $this->fail('the person said no');
        } catch (OAuthException $e) {
            $this->assertSame('access_denied', $e->errorCode);
        }

        $this->assertSame('c', OAuth::parseCallback('com.example.app:oauth2?code=c&state=s&iss=https%3A%2F%2Fi.example', 's', 'https://i.example'), 'an opaque private-use scheme has a query too');
    }

    public function testATokenTypeIsTheServersStringAndBearerWhenItSaysNone(): void
    {
        $http = new StubHttpClient(self::json(200, '{"access_token":"a1","token_type":"bearer"}'), self::json(200, '{"access_token":"a2"}'), self::json(200, '{"access_token":"a3","token_type":"BEARER"}'));
        $oauth = self::oauth($http);

        $this->assertSame('bearer', $oauth->refresh('r')->tokenType);
        $this->assertSame('Bearer', $oauth->refresh('r')->tokenType);
        $this->assertSame('BEARER', $oauth->refresh('r')->tokenType);
    }

    public function testAHugeMarginNeverOverflowsTheExpiry(): void
    {
        $set = new TokenSet('a', expiresAt: (new \DateTimeImmutable())->setTimestamp(time() + 3600));

        $this->assertTrue($set->expired(PHP_INT_MAX));
        $this->assertFalse($set->expired(PHP_INT_MIN));
        $this->assertFalse($set->expired(-PHP_INT_MAX));
        $this->assertFalse((new TokenSet('a'))->expired(PHP_INT_MAX), 'no expiry never expires');
        $this->assertTrue((new TokenSet('a', expiresAt: (new \DateTimeImmutable())->setTimestamp(0)))->expired(-1000), 'long gone stays gone');
        $this->assertTrue((new TokenSet('a', expiresAt: (new \DateTimeImmutable())->setTimestamp(time())))->expired(), 'the second of the end is over');
    }

    public function testATimeoutThatIsNotAPositiveFiniteNumberIsRefusedAndALongOneIsCapped(): void
    {
        foreach ([0.0, -1.0, NAN, INF, -INF] as $timeout) {
            try {
                new OAuth(clientId: 'a', timeout: $timeout);
                $this->fail('timeout ' . $timeout);
            } catch (ConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }

        $property = new \ReflectionProperty(OAuth::class, 'timeout');

        $this->assertSame(3600.0, $property->getValue(new OAuth(clientId: 'a', timeout: 1e12)));
        $this->assertSame(3600.0, $property->getValue(new OAuth(clientId: 'a', timeout: 3600.0)));
        $this->assertSame(0.5, $property->getValue(new OAuth(clientId: 'a', timeout: 0.5)));
        $this->assertSame(OAuth::MAX_TIMEOUT, 3600.0);
    }

    public function testAClientMetadataDocumentFollowsTheRulesOfTheServer(): void
    {
        $ok = ['https://a.example/cb'];
        $bad = [
            'a query'                  => new ClientMetadataDocument('https://app.example/c.json?x=1', 'x', $ok),
            'an empty query'           => new ClientMetadataDocument('https://app.example/c.json?', 'x', $ok),
            'user information'         => new ClientMetadataDocument('https://bob:pw@app.example/c.json', 'x', $ok),
            'a user'                   => new ClientMetadataDocument('https://bob@app.example/c.json', 'x', $ok),
            'a dot segment'            => new ClientMetadataDocument('https://app.example/a/./c.json', 'x', $ok),
            'a dot-dot segment'        => new ClientMetadataDocument('https://app.example/a/../c.json', 'x', $ok),
            'an encoded dot segment'   => new ClientMetadataDocument('https://app.example/a/%2e%2E/c.json', 'x', $ok),
            'a client id over 100'     => new ClientMetadataDocument('https://app.example/' . str_repeat('a', 90), 'x', $ok),
            'a client name over 100'   => new ClientMetadataDocument('https://app.example/c.json', str_repeat('n', 101), $ok),
            'an http redirect'         => new ClientMetadataDocument('https://app.example/c.json', 'x', ['http://app.example/cb']),
            'an http subdomain of localhost' => new ClientMetadataDocument('https://app.example/c.json', 'x', ['http://app.localhost/cb']),
            'a redirect with a fragment'     => new ClientMetadataDocument('https://app.example/c.json', 'x', ['https://app.example/cb#f']),
            'a redirect with user info'      => new ClientMetadataDocument('https://app.example/c.json', 'x', ['https://bob@app.example/cb']),
            'a javascript redirect'          => new ClientMetadataDocument('https://app.example/c.json', 'x', ['javascript:alert(1)']),
            'a scheme with no dot'           => new ClientMetadataDocument('https://app.example/c.json', 'x', ['myapp:/cb']),
            'a custom scheme with no path'   => new ClientMetadataDocument('https://app.example/c.json', 'x', ['com.example.app:']),
            'a browser scheme with a host'   => new ClientMetadataDocument('https://app.example/c.json', 'x', ['file://app.example/cb']),
            'a redirect over 2048'           => new ClientMetadataDocument('https://app.example/c.json', 'x', ['https://app.example/' . str_repeat('a', 2048)]),
            'an empty redirect'              => new ClientMetadataDocument('https://app.example/c.json', 'x', ['']),
        ];

        foreach ($bad as $name => $document) {
            try {
                $document->toJson();
                $this->fail($name);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (['https://app.example/cb', 'http://localhost:8080/cb', 'http://127.0.0.1/cb', 'http://[::1]:9/cb', 'com.example.app:/oauth2redirect', 'com.example.app://cb'] as $redirect) {
            $this->assertStringContainsString('redirect_uris', (new ClientMetadataDocument('https://app.example/c.json', str_repeat('n', 100), [$redirect]))->toJson(), $redirect);
        }

        $this->assertStringContainsString('client_id', (new ClientMetadataDocument('https://app.example/' . str_repeat('a', 80), 'x', $ok))->toJson(), 'a client id of exactly 100 characters');
        $this->assertSame(100, strlen('https://app.example/' . str_repeat('a', 80)));
    }

    public function testASecondaryFieldOfARegistrationNeverLosesTheOneTimeSecret(): void
    {
        $answers = [
            '{"client_id":"c1","client_secret":"s1","client_id_issued_at":1.7e9,"client_secret_expires_at":1.5}',
            '{"client_id":"c2","client_secret":"s2","client_id_issued_at":"soon","client_secret_expires_at":1e30,"redirect_uris":"x","grant_types":[1,"a"],"client_name":7}',
            '{"client_id":"c3","client_secret":"s3","client_id_issued_at":[1],"client_secret_expires_at":null,"token_endpoint_auth_method":3,"response_types":{"a":1}}',
        ];
        $http  = new StubHttpClient(...array_map(static fn (string $body): Response => self::json(201, $body), $answers));
        $oauth = self::oauth($http);

        $first = $oauth->register(null, ['https://a/cb']);

        $this->assertSame('s1', $first->clientSecret);
        $this->assertSame(1700000000, $first->clientIdIssuedAt);
        $this->assertSame(1, $first->clientSecretExpiresAt);

        $second = $oauth->register(null, ['https://a/cb']);

        $this->assertSame('s2', $second->clientSecret);
        $this->assertSame(0, $second->clientIdIssuedAt);
        $this->assertGreaterThan(0, $second->clientSecretExpiresAt, 'a huge number is clamped, not wrapped');
        $this->assertSame([], $second->redirectUris);
        $this->assertSame(['a'], $second->grantTypes);
        $this->assertSame('', $second->clientName);

        $third = $oauth->register(null, ['https://a/cb']);

        $this->assertSame('s3', $third->clientSecret);
        $this->assertSame([], $third->responseTypes);
    }

    public function testABlankFieldOfTheDiscoveryDocumentKeepsTheEndpointYouConfigured(): void
    {
        $oauth = new OAuth('https://api.example', 'a', authorizationEndpoint: 'https://app.example/authorize', tokenEndpoint: 'https://api.example/custom/token', registrationEndpoint: 'https://api.example/custom/register');
        $blank = $oauth->withMetadata(new OAuthMetadata(issuer: 'https://api.example'));

        $this->assertStringStartsWith('https://app.example/authorize?', $blank->newAuthorizationRequest('https://a/cb')->url);

        $http  = new StubHttpClient(self::json(200, self::GOOD_TOKEN), self::json(201, '{"client_id":"x"}'));
        $blank = (new OAuth('https://api.example', 'a', httpClient: $http, tokenEndpoint: 'https://api.example/custom/token', registrationEndpoint: 'https://api.example/custom/register'))->withMetadata(new OAuthMetadata());
        $blank->refresh('r');
        $blank->register(null, ['https://a/cb']);

        $this->assertSame('/custom/token', $http->requests[0]->getUri()->getPath());
        $this->assertSame('/custom/register', $http->requests[1]->getUri()->getPath());

        $http   = new StubHttpClient(self::json(200, self::GOOD_TOKEN));
        $merged = (new OAuth('https://api.example', 'a', httpClient: $http, tokenEndpoint: 'https://api.example/custom/token'))->withMetadata(new OAuthMetadata(tokenEndpoint: 'https://api.example/oauth/token'));
        $merged->refresh('r');

        $this->assertSame('/oauth/token', $http->requests[0]->getUri()->getPath(), 'a field the server did say replaces the explicit one');
    }

    public function testATokenSetIsRebuiltFromTheFourFieldsAppStoresAndRefreshes(): void
    {
        $http  = new StubHttpClient(self::json(200, self::GOOD_TOKEN), self::json(200, '{"access_token":"a2","expires_in":60,"refresh_token":"r3"}'));
        $oauth = self::oauth($http);
        $first = $oauth->refresh('r1');

        $stored = json_encode(['access' => $first->accessToken, 'refresh' => $first->refreshToken, 'expires' => $first->expiresAt?->getTimestamp(), 'scopes' => $first->scopes], JSON_THROW_ON_ERROR);
        $row    = json_decode($stored, true, 512, JSON_THROW_ON_ERROR);
        $again  = new TokenSet($row['access'], refreshToken: $row['refresh'], scopes: $row['scopes'], expiresAt: (new \DateTimeImmutable())->setTimestamp($row['expires']));

        $this->assertSame('Bearer', $again->tokenType);
        $this->assertSame($first->scopes, $again->scopes);
        $this->assertEquals($first->expiresAt, $again->expiresAt);
        $this->assertFalse($again->expired());
        $this->assertSame('a2', $oauth->refresh((string) $again->refreshToken)->accessToken);
        $this->assertSame('r2', self::form($http->requests[1])['refresh_token']);
    }

    public function testNoExceptionOfARequestChainsACauseThatCarriesTheBody(): void
    {
        $oauth = new OAuth('https://api.example', 'app', 'xyzzy-client', httpClient: new StubHttpClient(new ConnectException('Connection refused', new Request('POST', 'https://api.example/oauth/token', [], 'client_secret=xyzzy-client')), new ConnectException('timed out', new Request('POST', 'https://api.example/oauth/token', [], 'client_secret=xyzzy-client'))));

        foreach ([ConnectionException::class, TimeoutException::class] as $class) {
            try {
                $oauth->refresh('xyzzy-refresh');
                $this->fail($class);
            } catch (TradersPostException $e) {
                $this->assertInstanceOf($class, $e);
                $this->assertNull($e->getPrevious(), 'the transport exception carries the request, whose body holds the secrets');
            }
        }
    }

    public function testAGzipAnswerIsReadThroughTheStreamWithNoWarning(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        $this->assertIsArray($pair);

        fwrite($pair[1], (string) gzencode('{"issuer":"https://api.example","token_endpoint":"https://api.example/oauth/token"}'));
        fclose($pair[1]);

        $warnings = [];
        set_error_handler(static function (int $no, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            $body   = new \GuzzleHttp\Psr7\InflateStream(Utils::streamFor($pair[0]));
            $oauth  = new OAuth('https://api.example', 'a', httpClient: new StubHttpClient(new Response(200, ['Content-Encoding' => 'gzip'], $body)), timeout: 5);
            $result = $oauth->discover();
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
        $this->assertSame('https://api.example/oauth/token', $result->tokenEndpoint);
    }

    public function testTheDefaultClientAsksForNoEncodingAndRefusesWhatItWasNotAskedFor(): void
    {
        $http = new StubHttpClient(self::json(200, self::GOOD_TOKEN));

        self::oauth($http)->refresh('r');

        $this->assertSame('identity', $http->requests[0]->getHeaderLine('Accept-Encoding'));
    }

    public function testADripOfHeadersEndsAtTheDeadlineOfTheDefaultClient(): void
    {
        if (! function_exists('curl_init')) {
            $this->markTestSkipped('the total deadline of the default client needs ext-curl');
        }

        $server = $this->server('drip');
        $oauth  = new OAuth('http://127.0.0.1:' . $server['port'], 'a', timeout: 0.3);
        $start  = hrtime(true);

        try {
            $oauth->discover();
            $this->fail('the headers never end');
        } catch (TimeoutException $e) {
            $this->assertNotInstanceOf(OAuthException::class, $e);
            $this->assertLessThan(4.0, (hrtime(true) - $start) / 1e9, 'a header every tenth of a second kept the worker for the whole drip');
        } finally {
            proc_terminate($server['process']);
            proc_close($server['process']);
        }
    }

    public function testAnAnswerOverTheLimitIsABadResponseOnTheDefaultClient(): void
    {
        $server = $this->server('big');
        $oauth  = new OAuth('http://127.0.0.1:' . $server['port'], 'a', timeout: 5);

        try {
            $oauth->discover();
            $this->fail('3 MiB of answer');
        } catch (OAuthException $e) {
            $this->assertSame(OAuthException::BAD_RESPONSE, $e->errorCode);
        } finally {
            proc_terminate($server['process']);
            proc_close($server['process']);
        }
    }

    /** @return array{process: resource, port: int} */
    private function server(string $mode): array
    {
        $process = proc_open([PHP_BINARY, __DIR__ . '/Support/slow-server.php', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        $this->assertIsResource($process);

        return ['process' => $process, 'port' => (int) trim((string) fgets($pipes[1]))];
    }
}
