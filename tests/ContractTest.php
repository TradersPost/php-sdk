<?php

declare(strict_types=1);

namespace TradersPost\Tests;

use PHPUnit\Framework\TestCase;
use TradersPost\Api\AccountApi;
use TradersPost\Api\StrategiesApi;
use TradersPost\ApiException;
use TradersPost\Configuration;
use TradersPost\Model\StrategiesEnablePreviewed;
use TradersPost\Model\StrategiesEnableWritten;

/**
 * Contract tests: the generated client against the shared mock of the API (contract/server.js).
 * Set CONTRACT_BASE_URL (CI sets http://127.0.0.1:8089); without it they are skipped.
 */
final class ContractTest extends TestCase
{
    private const TOKEN = 'contract-test-token';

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
        $account = (new AccountApi(null, $this->configuration(self::TOKEN)))->accountGet();

        $this->assertSame('9a4c2e17-3d58-4b60-a1f9-7c0e5d8b3a26', $account->getId());
        $this->assertSame('Wage Capital', $account->getName());
        $this->assertTrue($account->getIsActive());
        $this->assertSame('America/New_York', $account->getTimezone());
        $seen = $this->mock('/__requests');
        $this->assertCount(1, $seen);
        $this->assertSame('GET', $seen[0]['method']);
        $this->assertSame('/v1/account', $seen[0]['path']);
        $this->assertSame('Bearer ' . self::TOKEN, $seen[0]['headers']['authorization']);
    }

    public function testRequestsIdentifyThemselvesWithTheTraderspostPhpUserAgent(): void
    {
        (new AccountApi(null, $this->configuration(self::TOKEN)))->accountGet();

        $seen = $this->mock('/__requests');
        $this->assertStringStartsWith('traderspost-php/', $seen[0]['headers']['user-agent']);
    }

    public function testAccountGetWithAWrongTokenRaisesAnApiExceptionWithStatus401(): void
    {
        try {
            (new AccountApi(null, $this->configuration('wrong-token')))->accountGet();
            $this->fail('the call should have been refused');
        } catch (ApiException $e) {
            $this->assertSame(401, $e->getCode());
            $body = json_decode((string) $e->getResponseBody(), true);
            $this->assertSame('invalid_token', $body['code']);
        }
    }

    public function testStrategiesEnablePassesTheIdempotencyKey(): void
    {
        $outcome = (new StrategiesApi(null, $this->configuration(self::TOKEN)))->strategiesEnable('strat-1', 'key-123');

        $this->assertInstanceOf(StrategiesEnableWritten::class, $outcome);
        $this->assertTrue($outcome->getResult()->getEnabled());
        $this->assertTrue($outcome->getResult()->getChanged());
        $seen = $this->mock('/__requests');
        $this->assertCount(1, $seen);
        $this->assertSame('POST', $seen[0]['method']);
        $this->assertSame('/v1/strategies/strat-1/enable', $seen[0]['path']);
        $this->assertSame('key-123', $seen[0]['headers']['idempotency-key']);
        $this->assertSame('Bearer ' . self::TOKEN, $seen[0]['headers']['authorization']);
    }

    public function testStrategiesEnableWithDryRunAnswersThePreviewedBranch(): void
    {
        $outcome = (new StrategiesApi(null, $this->configuration(self::TOKEN)))->strategiesEnable('strat-1', null, true);

        $this->assertInstanceOf(StrategiesEnablePreviewed::class, $outcome);
        $this->assertTrue($outcome->getDryRun());
        $this->assertNull($outcome->getResult());
        $changes = $outcome->getPreview()->getWouldChange();
        $this->assertCount(1, $changes);
        $this->assertSame('b80bb774-0288-4fda-81f2-01890375a60c', $changes[0]->getId());
        $this->assertSame('Momentum', $changes[0]->getName());
        $seen = $this->mock('/__requests');
        $this->assertCount(1, $seen);
        $this->assertSame('POST', $seen[0]['method']);
        $this->assertSame('/v1/strategies/strat-1/enable', $seen[0]['path']);
        $this->assertSame(['dry_run' => 'true'], $seen[0]['query']);
    }

    private function configuration(string $token): Configuration
    {
        return (new Configuration())->setHost($this->baseUrl)->setAccessToken($token);
    }

    /** @return array<mixed> */
    private function mock(string $path): array
    {
        return json_decode((string) file_get_contents($this->baseUrl . $path), true, 512, JSON_THROW_ON_ERROR);
    }
}
