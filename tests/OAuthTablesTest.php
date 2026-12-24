<?php

declare(strict_types=1);

namespace TradersPost\Tests;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use TradersPost\Client;
use TradersPost\Exception\ConfigurationException;
use TradersPost\Exception\InvalidArgumentException;
use TradersPost\Exception\RateLimitException;
use TradersPost\OAuth\ClientMetadataDocument;
use TradersPost\OAuth\OAuth;
use TradersPost\OAuth\OAuthException;
use TradersPost\OAuth\Scope;
use TradersPost\OAuth\TokenSet;

/**
 * The behaviour tables every OAuth helper of the nine SDKs runs (contract/oauth-vectors.json): the cases are read from the file,
 * never copied here, so the SDKs cannot drift apart.
 */
final class OAuthTablesTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function vectors(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/oauth-vectors.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return list<array{0: string, 1: array<string, mixed>}> the cases of a table, each with a name that identifies it */
    private static function cases(string $table): array
    {
        $cases = [];

        foreach (self::vectors()[$table]['cases'] as $case) {
            $cases[] = [$table . ': ' . $case['name'], $case];
        }

        self::assertNotSame([], $cases, $table);

        return $cases;
    }

    private static function tokenAnswer(string $body, int $status = 200, array $headers = []): StubHttpClient
    {
        return new StubHttpClient(new Response($status, ['Content-Type' => 'application/json'] + $headers, $body));
    }

    private static function oauth(StubHttpClient $http): OAuth
    {
        return new OAuth('https://api.example.test', 'app-1', null, null, $http);
    }

    public function testTheCapIsTenYears(): void
    {
        $this->assertSame(315360000, self::vectors()['capSeconds']);
    }

    public function testEveryAddressIsAcceptedOrRefusedAsTheTableSays(): void
    {
        foreach (self::cases('addresses') as [$name, $case]) {
            $url   = $case['url'];
            $parts = parse_url($url);
            $leak  = is_array($parts) && isset($parts['user']) ? $parts['user'] . (isset($parts['pass']) ? ':' . $parts['pass'] : '') . '@' : null;
            $uses  = [
                'base URL'               => static fn () => new OAuth($url),
                'authorization endpoint' => static fn () => new OAuth(null, 'app-1', null, null, null, 30.0, authorizationEndpoint: $url),
                'token endpoint'         => static fn () => new OAuth(null, 'app-1', null, null, null, 30.0, tokenEndpoint: $url),
                'registration endpoint'  => static fn () => new OAuth(null, 'app-1', null, null, null, 30.0, registrationEndpoint: $url),
            ];

            foreach ($uses as $what => $make) {
                $label = $name . ' as ' . $what;

                if ($case['ok']) {
                    $this->assertInstanceOf(OAuth::class, $make(), $label);

                    continue;
                }

                try {
                    $make();
                    $this->fail($label . ': accepted');
                } catch (ConfigurationException $e) {
                    $this->assertErrorHidesTheAddress($e, $leak, $label);
                }
            }

            $label = $name . ' as the address of protectedResourceAt';
            $http  = self::tokenAnswer('{"resource":"https://api.example.test"}');

            if ($case['ok']) {
                self::oauth($http)->protectedResourceAt($url);
                $this->assertCount(1, $http->requests, $label);

                continue;
            }

            try {
                self::oauth($http)->protectedResourceAt($url);
                $this->fail($label . ': accepted');
            } catch (InvalidArgumentException $e) {
                $this->assertErrorHidesTheAddress($e, $leak, $label);
                $this->assertCount(0, $http->requests, $label);
            }
        }
    }

    private function assertErrorHidesTheAddress(\Throwable $e, ?string $userInfo, string $label): void
    {
        $this->assertStringNotContainsString('pw', $e->getMessage(), $label);

        if ($userInfo !== null) {
            $this->assertStringNotContainsString($userInfo, $e->getMessage(), $label);
        }
    }

    public function testEveryLifetimeGivesTheExpiryTheTableSays(): void
    {
        $vectors = self::vectors();

        foreach (self::cases('lifetimes') as [$name, $case]) {
            $answer = ['access_token' => 'at'];

            if (! ($case['absent'] ?? false)) {
                $answer['expires_in'] = $case['expiresIn'];
            }

            $before = time();
            $set    = self::oauth(self::tokenAnswer(json_encode($answer, JSON_THROW_ON_ERROR)))->refresh('r1');
            $after  = time();
            $expect = $case['expect'];

            if ($expect === 'none') {
                $this->assertNull($set->expiresAt, $name);
                $this->assertFalse($set->expired(PHP_INT_MAX), $name);

                continue;
            }

            $this->assertNotNull($set->expiresAt, $name);

            $seconds = match (true) {
                $expect === 'now'    => 0,
                $expect === 'capped' => $vectors['capSeconds'],
                default              => $expect,
            };

            $this->assertGreaterThanOrEqual($before + $seconds - 2, $set->expiresAt->getTimestamp(), $name);
            $this->assertLessThanOrEqual($after + $seconds + 2, $set->expiresAt->getTimestamp(), $name);

            if ($expect === 'now') {
                $this->assertTrue($set->expired(), $name);
            } else {
                $this->assertFalse($set->expired(0), $name);
                $this->assertTrue($set->expired($seconds + 60), $name);
            }
        }
    }

    public function testEveryRetryAfterIsReadAsTheTableSaysByTheOAuthHelpersAndTheClient(): void
    {
        $vectors = self::vectors();

        foreach (self::cases('retryAfter') as [$name, $case]) {
            $expect = $case['expect'];
            $want   = $expect === 'none' ? null : (float) ($expect === 'capped' ? $vectors['capSeconds'] : $expect);

            try {
                self::oauth(self::tokenAnswer('{"error":"temporarily_unavailable"}', 429, ['Retry-After' => $case['header']]))->refresh('r1');
                $this->fail($name . ': OAuth');
            } catch (OAuthException $e) {
                $this->assertSame($want, $e->retryAfter, $name . ' (OAuth)');
            }

            try {
                (new Client('token', httpClient: self::tokenAnswer('{}', 429, ['Retry-After' => $case['header']])))->account()->get();
                $this->fail($name . ': client');
            } catch (RateLimitException $e) {
                $this->assertSame($want, $e->retryAfter, $name . ' (client)');
            }
        }
    }

    public function testEveryTokenAnswerGivesTheTokensOrTheErrorTheTableSays(): void
    {
        foreach (self::cases('tokens') as [$name, $case]) {
            $http = self::tokenAnswer(json_encode($case['body'], JSON_THROW_ON_ERROR));

            if (isset($case['failure'])) {
                try {
                    self::oauth($http)->exchange('code', 'https://app.example.test/cb', str_repeat('v', 43));
                    $this->fail($name . ': accepted');
                } catch (OAuthException $e) {
                    $this->assertSame($case['failure'], $e->errorCode, $name);
                }

                continue;
            }

            $expect = $case['expect'];
            $set    = self::oauth($http)->exchange('code', 'https://app.example.test/cb', str_repeat('v', 43));

            $this->assertSame($expect['accessToken'], $set->accessToken, $name);
            $this->assertSame($expect['tokenType'], $set->tokenType, $name);
            $this->assertSame($expect['refreshToken'], $set->refreshToken, $name);
            $this->assertSame($expect['scopes'], $set->scopes, $name);
            $this->assertSame($expect['expires'] === 'set', $set->expiresAt !== null, $name);
        }
    }

    public function testEveryRegistrationAnswerGivesTheClientOrTheErrorTheTableSays(): void
    {
        foreach (self::cases('registrations') as [$name, $case]) {
            $http = self::tokenAnswer(json_encode($case['body'], JSON_THROW_ON_ERROR), 201);

            if (isset($case['failure'])) {
                try {
                    self::oauth($http)->register('App', ['https://app.example.test/cb']);
                    $this->fail($name . ': accepted');
                } catch (OAuthException $e) {
                    $this->assertSame($case['failure'], $e->errorCode, $name);
                }

                continue;
            }

            $client = self::oauth($http)->register('App', ['https://app.example.test/cb']);

            $this->assertSame($case['expect']['clientId'], $client->clientId, $name);
            $this->assertSame($case['expect']['clientSecret'], $client->clientSecret, $name);
        }
    }

    public function testEveryClientMetadataDocumentIsWrittenOrRefusedAsTheTableSays(): void
    {
        foreach (self::cases('clientMetadata') as [$name, $case]) {
            $document = new ClientMetadataDocument($case['clientId'], $case['clientName'], $case['redirectUris']);

            if ($case['ok']) {
                $this->assertSame($case['clientId'], json_decode($document->toJson(), true)['client_id'], $name);

                continue;
            }

            try {
                $document->toJson();
                $this->fail($name . ': accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** The class each operation of the manifest belongs to; a manifest edit that adds an operation fails here until it is placed. */
    private const OPERATION_CLASSES = [
        'construct'                  => [OAuth::class, '__construct'],
        'withMetadata'               => [OAuth::class, 'withMetadata'],
        'discover'                   => [OAuth::class, 'discover'],
        'protectedResource'          => [OAuth::class, 'protectedResource'],
        'protectedResourceAt'        => [OAuth::class, 'protectedResourceAt'],
        'resourceMetadataUrl'        => [OAuth::class, 'resourceMetadataUrl'],
        'newCodeVerifier'            => [OAuth::class, 'newCodeVerifier'],
        'codeChallenge'              => [OAuth::class, 'codeChallenge'],
        'newAuthorizationRequest'    => [OAuth::class, 'newAuthorizationRequest'],
        'parseCallback'              => [OAuth::class, 'parseCallback'],
        'exchange'                   => [OAuth::class, 'exchange'],
        'refresh'                    => [OAuth::class, 'refresh'],
        'register'                   => [OAuth::class, 'register'],
        'clientMetadataDocumentJson' => [ClientMetadataDocument::class, 'toJson'],
        'defaultScopes'              => [Scope::class, 'defaults'],
        'tokenSet.expired'           => [TokenSet::class, 'expired'],
    ];

    public function testEveryPublicNameOfTheManifestExists(): void
    {
        $api = self::vectors()['api'];

        foreach (['operations', 'types', 'errorCodes', 'errorCodeNames', 'errorFields', 'tokenSetFields', 'authorizationRequestFields', 'registeredClientFields', 'scopes'] as $section) {
            $this->assertArrayHasKey($section, $api, $section);
        }

        $this->assertSame(array_keys(self::OPERATION_CLASSES), array_keys($api['operations']), 'the operations of the manifest');

        foreach ($api['operations'] as $operation => $names) {
            $name = $names['php'];
            [$class, $method] = self::OPERATION_CLASSES[$operation];

            if ($operation === 'construct') {
                $this->assertSame($name, (new ReflectionClass($class))->getShortName(), $operation);
            }

            $this->assertTrue(method_exists($class, $method), $operation);

            if ($operation !== 'construct') {
                $this->assertSame($method, $name, $operation);
            }
        }

        foreach ($api['types'] as $type => $names) {
            if ($names['php'] === null) {
                continue;
            }

            $this->assertTrue(class_exists('TradersPost\\OAuth\\' . $names['php']) || enum_exists('TradersPost\\OAuth\\' . $names['php']), $type);
        }

        $codes = $api['errorCodes'];

        foreach ($api['errorCodeNames'] as $code => $names) {
            $this->assertContains($code, $codes, $code);
            $this->assertSame($code, constant(OAuthException::class . '::' . $names['php']), $code);
        }

        $this->assertSame(count($codes), count($api['errorCodeNames']));

        $this->assertProperties(OAuthException::class, $api['errorFields']);
        $this->assertProperties(TokenSet::class, $api['tokenSetFields']);
        $this->assertProperties(\TradersPost\OAuth\AuthorizationRequest::class, $api['authorizationRequestFields']);
        $this->assertProperties(\TradersPost\OAuth\RegisteredClient::class, $api['registeredClientFields']);

        foreach ($api['scopes'] as $value => $names) {
            $member = $names['php'];

            if ($value === 'defaults') {
                $this->assertTrue(method_exists(Scope::class, $member), 'the defaults helper');

                continue;
            }

            $this->assertSame($value, constant(Scope::class . '::' . $member)->value, $value);
        }

        $this->assertSame(array_map(static fn (Scope $scope) => $scope->value, Scope::defaults()), self::vectors()['defaultScopes']);
    }

    /** @param array<string, array<string, string|null>> $fields */
    private function assertProperties(string $class, array $fields): void
    {
        foreach ($fields as $field => $names) {
            if ($names['php'] === null) {
                continue;
            }

            // a secret is a property of the docblock, read through `__get`, so that no dumper finds it
            $documented = preg_match('/@property-read [^\n]*\$' . $names['php'] . '\b/', (string) (new \ReflectionClass($class))->getDocComment()) === 1;
            $this->assertTrue(property_exists($class, $names['php']) || $documented, $class . '::$' . $names['php'] . ' (' . $field . ')');
        }
    }
}
