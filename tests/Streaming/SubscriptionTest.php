<?php

declare(strict_types=1);

namespace TradersPost\Tests\Streaming;

use PHPUnit\Framework\TestCase;
use TradersPost\Streaming\Subscription;

final class SubscriptionTest extends TestCase
{
    public function testAccountIdsAreSentInLowerCaseSinceTheGatewayComparesThemExactly(): void
    {
        $accounts = ['AB12CD34-AAAA', ['connection_account_id' => 'EF56-BBBB', 'mode' => 'paper']];
        $sent     = ['ab12cd34-aaaa', ['connection_account_id' => 'ef56-bbbb', 'mode' => 'paper']];

        foreach ([Subscription::quotes(['AAPL'], accounts: $accounts), Subscription::orders($accounts), Subscription::positions($accounts), Subscription::trade($accounts)] as $subscription) {
            $this->assertSame($sent, $subscription->command('1')['accounts']);
        }

        $this->assertSame('all', Subscription::orders()->command('1')['accounts']);
    }
}
