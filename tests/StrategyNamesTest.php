<?php

declare(strict_types=1);

namespace TradersPost\Tests\Example;

use PHPUnit\Framework\TestCase;
use TradersPost\ClientInterface;
use TradersPost\Exception\NotFoundException;
use TradersPost\StrategiesResourceInterface;

/** Your code: it takes the interface, so a test passes a mock. */
final class StrategyNames
{
    public function __construct(private readonly ClientInterface $client)
    {
    }

    public function of(string $id): ?string
    {
        try {
            return $this->client->strategies()->get($id)->getName();
        } catch (NotFoundException) {
            return null;
        }
    }
}

final class StrategyNamesTest extends TestCase
{
    public function testAMissingStrategyHasNoName(): void
    {
        $strategies = $this->createMock(StrategiesResourceInterface::class);
        $strategies->method('get')->willThrowException(new NotFoundException('No such strategy.', 404, 'not_found'));
        $client = $this->createMock(ClientInterface::class);
        $client->method('strategies')->willReturn($strategies);

        $this->assertNull((new StrategyNames($client))->of('missing'));
    }
}
