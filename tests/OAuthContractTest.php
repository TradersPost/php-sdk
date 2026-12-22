<?php

declare(strict_types=1);

namespace TradersPost\Tests;

use PHPUnit\Framework\TestCase;
use TradersPost\OAuth\ClientAuthMethod;
use TradersPost\OAuth\OAuth;
use TradersPost\OAuth\OAuthException;
use TradersPost\OAuth\Scope;

/**
 * Contract tests of the OAuth helpers against the shared mock of the API (contract/server.js).
 * Set CONTRACT_BASE_URL (CI sets http://127.0.0.1:8089); without it they are skipped.
 */
final class OAuthContractTest extends TestCase
{
    private string $baseUrl;

    protected function setUp(): void
    {
        $baseUrl = getenv('CONTRACT_BASE_URL');

        if ($baseUrl === false || $baseUrl === '') {
            $this->markTestSkipped('CONTRACT_BASE_URL is not set: start `node contract/server.js` and set it to run the contract tests');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
        $this->mock('/__reset');
    }

    private function oauth(string $clientId = '', ?string $secret = null, ?ClientAuthMethod $auth = null): OAuth
    {
        return new OAuth($this->baseUrl, $clientId, $secret, $auth);
    }

    /** @return array<array-key, mixed> */
    private function mock(string $path): array
    {
        return json_decode((string) file_get_contents($this->baseUrl . $path), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return list<string> the bodies the mock recorded for a path, oldest first */
    private function bodiesTo(string $path): array
    {
        $bodies = [];

        foreach ($this->mock('/__requests') as $request) {
            if ($request['path'] === $path) {
                $bodies[] = (string) $request['body'];
            }
        }

        return $bodies;
    }

    public function testSigningInFromTheAuthorizationRequestToARefreshedToken(): void
    {
        $meta = $this->oauth('contract-public')->discover();

        $this->assertTrue($meta->authorizationResponseIssParameterSupported);
        $this->assertStringEndsWith('/oauth/token', $meta->tokenEndpoint);

        $oauth   = $this->oauth('contract-public')->withMetadata($meta);
        $request = $oauth->newAuthorizationRequest('https://app.example/cb', Scope::defaults());

        $this->assertStringStartsWith($meta->authorizationEndpoint . '?', $request->url);

        $code = OAuth::parseCallback('https://app.example/cb?code=contract-code&state=' . rawurlencode($request->state) . '&iss=' . rawurlencode($meta->issuer), $request->state, $meta->issuer);
        $set  = $oauth->exchange($code, 'https://app.example/cb', $request->codeVerifier);

        $this->assertSame('contract-access-1', $set->accessToken);
        $this->assertSame('contract-refresh', $set->refreshToken);
        $this->assertFalse($set->expired());

        parse_str($this->bodiesTo('/oauth/token')[0], $sent);

        parse_str((string) parse_url($request->url, PHP_URL_QUERY), $query);

        $this->assertSame($query['code_challenge'], OAuth::codeChallenge($sent['code_verifier']), 'the challenge of the authorization URL is S256 of the verifier the exchange sent');

        $renewed = $oauth->refresh((string) $set->refreshToken, [Scope::READ_ACCOUNT]);

        $this->assertSame('contract-access-2', $renewed->accessToken);
        $this->assertSame('contract-refresh-2', $renewed->refreshToken);
        $this->assertCount(1, $renewed->scopes);

        foreach ($this->mock('/__requests') as $seen) {
            $this->assertArrayNotHasKey('authorization', $seen['headers'], 'no bearer token');
            $this->assertStringStartsWith('traderspost-php/', $seen['headers']['user-agent']);
        }
    }

    public function testAConfidentialAppProvesItselfAsPostOrBasicAndAWrongSecretIsRefused(): void
    {
        foreach ([ClientAuthMethod::CLIENT_SECRET_POST, ClientAuthMethod::CLIENT_SECRET_BASIC] as $method) {
            $set = $this->oauth('contract-confidential', 'contract-secret', $method)->refresh('contract-refresh');

            $this->assertSame('contract-access-2', $set->accessToken, $method->value);

            try {
                $this->oauth('contract-confidential', 'wrong', $method)->refresh('contract-refresh');
                $this->fail($method->value . ': the wrong secret was accepted');
            } catch (OAuthException $e) {
                $this->assertSame('invalid_client', $e->errorCode);
                $this->assertSame(401, $e->status);
                $this->assertSame($method === ClientAuthMethod::CLIENT_SECRET_BASIC, str_starts_with((string) $e->challenge, 'Basic'), $method->value . ': challenge ' . $e->challenge);
            }
        }
    }

    public function testTheErrorsOfTheTokenEndpointAreOAuthExceptions(): void
    {
        $oauth    = $this->oauth('contract-public');
        $verifier = OAuth::newCodeVerifier();
        $cases    = [
            'a used code'                 => [static fn () => $oauth->exchange('contract-used-code', 'https://a/cb', $verifier), 'invalid_grant'],
            'a revoked refresh token'     => [static fn () => $oauth->refresh('contract-revoked'), 'invalid_grant'],
            'a scope the grant never had' => [static fn () => $oauth->refresh('contract-refresh', ['read:everything']), 'invalid_scope'],
            'another resource'            => [static fn () => $oauth->refresh('contract-refresh', resource: 'https://other.example/'), 'invalid_target'],
        ];

        foreach ($cases as $name => [$call, $code]) {
            try {
                $call();
                $this->fail($name);
            } catch (OAuthException $e) {
                $this->assertSame($code, $e->errorCode, $name);
                $this->assertSame(400, $e->status, $name);
            }
        }

        try {
            $this->oauth('contract-limited')->refresh('contract-refresh');
            $this->fail('a limited app');
        } catch (OAuthException $e) {
            $this->assertSame('temporarily_unavailable', $e->errorCode);
            $this->assertSame(429, $e->status);
            $this->assertSame(1.0, $e->retryAfter);
        }
    }

    public function testTheRefreshTokenRotatesAndAnOldOneRevokesTheChain(): void
    {
        $oauth = $this->oauth('contract-public');

        $first = $oauth->refresh('contract-rot-php.0');
        $this->assertSame('contract-rot-php.1', $first->refreshToken);

        $second = $oauth->refresh((string) $first->refreshToken);
        $this->assertSame('contract-rot-php.2', $second->refreshToken);

        foreach (['contract-rot-php.0' => 'an old token', 'contract-rot-php.2' => 'the newest token of a revoked chain'] as $token => $name) {
            try {
                $oauth->refresh($token);
                $this->fail($name);
            } catch (OAuthException $e) {
                $this->assertSame('invalid_grant', $e->errorCode, $name);
                $this->assertSame(400, $e->status, $name);
            }
        }
    }

    public function testRegisteringAnAppAndReadingTheProtectedResource(): void
    {
        $oauth  = $this->oauth();
        $public = $oauth->register('My app', ['https://app.example/cb']);

        $this->assertSame('contract-public', $public->clientId);
        $this->assertNull($public->clientSecret);

        $confidential = $oauth->register(null, ['https://app.example/cb'], ClientAuthMethod::CLIENT_SECRET_POST);

        $this->assertSame('contract-secret', $confidential->clientSecret);

        try {
            $oauth->register(null, array_fill(0, 21, ''));
            $this->fail('too many redirect uris');
        } catch (OAuthException $e) {
            $this->assertSame('invalid_redirect_uri', $e->errorCode);
        }

        $this->assertCount(1, $oauth->protectedResource()->authorizationServers);
    }
}
