<?php

declare(strict_types=1);

namespace TradersPost\Tests\Example;

use TradersPost\ClientInterface;
use TradersPost\Exception\NotFoundException;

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
