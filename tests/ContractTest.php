<?php

declare(strict_types=1);

namespace TradersPost\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TradersPost\Client;
use TradersPost\Exception\AuthenticationException;
use TradersPost\Exception\ConflictException;
use TradersPost\Exception\ConnectionException;
use TradersPost\Exception\NotFoundException;
use TradersPost\Exception\PermissionException;
use TradersPost\Exception\RateLimitException;
use TradersPost\Exception\ServerException;
use TradersPost\Exception\TradersPostException;
use TradersPost\Exception\ValidationException;

/**
 * Contract tests: the client against the shared mock of the API (contract/server.js).
 * Set CONTRACT_BASE_URL (CI sets http://127.0.0.1:8089); without it they are skipped.
 */
final class ContractTest extends TestCase
{
    private const TOKEN = 'contract-test-token';

    /** An id the mock answers with the problem of the status it ends in. */
    private const THEN = '00000000-0000-0000-0000-000000000%d';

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

    public function testAccountGetSendsTheBearerTokenAndParsesTheAccount(): void
    {
        $account = $this->client(self::TOKEN)->account()->get();

        $this->assertSame('9a4c2e17-3d58-4b60-a1f9-7c0e5d8b3a26', $account->getId());
        $this->assertSame('Wage Capital', $account->getName());
        $this->assertTrue($account->getIsActive());
        $this->assertSame('America/New_York', $account->getTimezone());
        $seen = $this->mock('/__requests');
        $this->assertCount(1, $seen);
        $this->assertSame('GET', $seen[0]['method']);
        $this->assertSame('/v1/account', $seen[0]['path']);
        $this->assertSame('Bearer ' . self::TOKEN, $seen[0]['headers']['authorization']);
        $this->assertArrayNotHasKey('idempotency-key', $seen[0]['headers']);
    }

    public function testRequestsIdentifyThemselvesWithTheTraderspostPhpUserAgent(): void
    {
        $this->client(self::TOKEN)->account()->get();

        $seen = $this->mock('/__requests');
        $this->assertStringStartsWith('traderspost-php/', $seen[0]['headers']['user-agent']);
    }

    public function testAWrongTokenRaisesAnAuthenticationExceptionWithItsProblem(): void
    {
        try {
            $this->client('wrong-token')->account()->get();
            $this->fail('the call should have been refused');
        } catch (AuthenticationException $e) {
            $this->assertSame(401, $e->status);
            $this->assertSame('invalid_token', $e->problemCode);
            $this->assertSame('invalid_token', $e->problem?->getCode());
            $this->assertInstanceOf(TradersPostException::class, $e);
            $this->assertCount(1, $this->mock('/__requests'));
        }
    }

    public function testEnableAnswersTheResultAndSendsTheCallersIdempotencyKey(): void
    {
        $enabled = $this->client(self::TOKEN)->strategies()->enable('strat-1', 'key-123');

        $this->assertTrue($enabled->getEnabled());
        $this->assertTrue($enabled->getChanged());
        $seen = $this->mock('/__requests');
        $this->assertCount(1, $seen);
        $this->assertSame('POST', $seen[0]['method']);
        $this->assertSame('/v1/strategies/strat-1/enable', $seen[0]['path']);
        $this->assertSame([], $seen[0]['query']);
        $this->assertSame('key-123', $seen[0]['headers']['idempotency-key']);
        $this->assertSame('Bearer ' . self::TOKEN, $seen[0]['headers']['authorization']);
    }

    public function testAWriteWithoutAKeyGetsOne(): void
    {
        $this->client(self::TOKEN)->strategies()->enable('strat-1');

        $seen = $this->mock('/__requests');
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $seen[0]['headers']['idempotency-key']);
    }

    public function testAWriteAnsweredIdempotencyInProgressHasAnUnknownOutcomeAndNamesItsKey(): void
    {
        $strategies = $this->client(self::TOKEN)->strategies();

        foreach (['00000000-0000-0000-0000-00000000a409', '00000000-0000-0000-0000-00000000b409'] as $id) {
            try {
                $strategies->enable($id, idempotencyKey: 'key-123');
                $this->fail('the call should have been refused');
            } catch (ConflictException $e) {
                $this->assertSame('idempotency_in_progress', $e->problemCode);
                $this->assertTrue($e->outcomeUnknown);
                $this->assertFalse($e->isRetryable());
                $this->assertSame('key-123', $e->idempotencyKey);
            }
        }

        foreach ([
            static fn () => $strategies->previewEnable('00000000-0000-0000-0000-00000000a409'),
            static fn () => $strategies->get('00000000-0000-0000-0000-00000000a409'),
            static fn () => $strategies->enable('00000000-0000-0000-0000-000000000409'),
        ] as $call) {
            try {
                $call();
                $this->fail('the call should have been refused');
            } catch (ConflictException $e) {
                $this->assertFalse($e->outcomeUnknown);
            }
        }
    }

    public function testPreviewEnableAnswersThePreview(): void
    {
        $preview = $this->client(self::TOKEN)->strategies()->previewEnable('strat-1');

        $changes = $preview->getWouldChange();
        $this->assertCount(1, $changes);
        $this->assertSame('b80bb774-0288-4fda-81f2-01890375a60c', $changes[0]->getId());
        $this->assertSame('Momentum', $changes[0]->getName());
        $seen = $this->mock('/__requests');
        $this->assertCount(1, $seen);
        $this->assertSame('POST', $seen[0]['method']);
        $this->assertSame('/v1/strategies/strat-1/enable', $seen[0]['path']);
        $this->assertSame(['dry_run' => 'true'], $seen[0]['query']);
    }

    public function testListAllWalksEveryPageThroughTheCursor(): void
    {
        $names = [];

        foreach ($this->client(self::TOKEN)->strategies()->listAll(limit: 1) as $strategy) {
            $names[] = $strategy->getName();
        }

        $this->assertSame(['Momentum', 'Mean reversion'], $names);
        $seen = $this->mock('/__requests');
        $this->assertCount(2, $seen);
        $this->assertSame('1', $seen[0]['query']['limit']);
        $this->assertArrayNotHasKey('cursor', $seen[0]['query']);
        $this->assertSame('page2', $seen[1]['query']['cursor']);
    }

    /** @return iterable<string, array{int, class-string<TradersPostException>}> */
    public static function errors(): iterable
    {
        yield '401' => [401, AuthenticationException::class];
        yield '402' => [402, \TradersPost\Exception\PaymentRequiredException::class];
        yield '403' => [403, PermissionException::class];
        yield '404' => [404, NotFoundException::class];
        yield '409' => [409, ConflictException::class];
        yield '422' => [422, ValidationException::class];
        yield '429' => [429, RateLimitException::class];
        yield '500' => [500, ServerException::class];
        yield '502' => [502, ServerException::class];
        yield '503' => [503, ServerException::class];
    }

    /** @param class-string<TradersPostException> $class */
    #[DataProvider('errors')]
    public function testEachStatusIsItsOwnException(int $status, string $class): void
    {
        try {
            $this->client(self::TOKEN)->strategies()->get(sprintf(self::THEN, $status));
            $this->fail('the call should have failed');
        } catch (TradersPostException $e) {
            $this->assertInstanceOf($class, $e);
            $this->assertSame($status, $e->status);
            $this->assertSame('req-' . $status, $e->requestId);
            $this->assertStringContainsString((string) $status, $e->getMessage());
            $this->assertNotNull($e->problemCode);
            $this->assertSame(match ($status) { 429 => 1.0, 503 => 0.0, default => null }, $e->retryAfter);
            $this->assertCount(1, $this->mock('/__requests'), 'the SDK never retries');
        }
    }

    public function testAValidationErrorListsTheRefusedFields(): void
    {
        try {
            $this->client(self::TOKEN)->strategies()->get(sprintf(self::THEN, 422));
            $this->fail('the call should have failed');
        } catch (ValidationException $e) {
            $this->assertCount(1, $e->errors());
            $this->assertSame('quantity', $e->errors()[0]->getField());
            $this->assertSame('Must be a decimal sent as a string.', $e->errors()[0]->getMessage());
            $this->assertCount(1, $this->mock('/__requests'), 'a 422 is not retried');
        }
    }

    public function testANotFoundIsNotRetried(): void
    {
        try {
            $this->client(self::TOKEN)->strategies()->get(sprintf(self::THEN, 404));
            $this->fail('the call should have failed');
        } catch (NotFoundException) {
            $this->assertCount(1, $this->mock('/__requests'));
        }
    }

    public function testACallerThatRepeatsAWriteWithTheKeyOfTheFailureGetsItAppliedOnce(): void
    {
        $id = '00000000-0000-0000-0000-00000000f503'; // the mock: a 503 the first time, the normal answer after

        try {
            $this->client(self::TOKEN)->strategies()->enable($id);
            $this->fail('the first call should have failed');
        } catch (ServerException $e) {
            $this->assertNotNull($e->idempotencyKey);
            $enabled = $this->client(self::TOKEN)->strategies()->enable($id, idempotencyKey: $e->idempotencyKey);
        }

        $this->assertTrue($enabled->getEnabled());
        $seen = $this->mock('/__requests');
        $this->assertCount(2, $seen, 'one try of the SDK, one of the caller');
        $this->assertNotEmpty($seen[0]['headers']['idempotency-key']);
        $this->assertSame($seen[0]['headers']['idempotency-key'], $seen[1]['headers']['idempotency-key']);
    }

    public function testAReadAndAWriteThatFailWithoutRetryAfterAreSentOnce(): void
    {
        try {
            $this->client(self::TOKEN)->strategies()->enable(sprintf(self::THEN, 502));
            $this->fail('the call should have failed');
        } catch (ServerException) {
            $this->assertCount(1, $this->mock('/__requests'));
        }

        $this->mock('/__reset');

        try {
            $this->client(self::TOKEN)->strategies()->get(sprintf(self::THEN, 502));
            $this->fail('the call should have failed');
        } catch (ServerException) {
            $this->assertCount(1, $this->mock('/__requests'));
        }
    }

    public function testA429ExposesTheTimeTheApiAskedAndIsNotWaitedFor(): void
    {
        try {
            $this->client(self::TOKEN)->strategies()->enable('00000000-0000-0000-0000-00000000f429');
            $this->fail('the call should have failed');
        } catch (RateLimitException $e) {
            $this->assertSame(1.0, $e->retryAfter);
            $this->assertCount(1, $this->mock('/__requests'));
        }
    }

    public function testTheMockSeesTheExtraHeadersOfACall(): void
    {
        $this->client(self::TOKEN)->account()->get(options: new \TradersPost\RequestOptions(headers: ['X-Trace-Id' => 'trace-42']));

        $seen = $this->mock('/__requests');
        $this->assertSame('trace-42', $seen[0]['headers']['x-trace-id']);
    }

    public function testAnUnreachableApiIsAConnectionException(): void
    {
        $this->expectException(ConnectionException::class);

        (new Client(self::TOKEN, 'http://127.0.0.1:1'))->account()->get();
    }

    private function client(string $token): Client
    {
        return new Client($token, $this->baseUrl);
    }

    /** @return array<mixed> */
    private function mock(string $path): array
    {
        return json_decode((string) file_get_contents($this->baseUrl . $path), true, 512, JSON_THROW_ON_ERROR);
    }
}
