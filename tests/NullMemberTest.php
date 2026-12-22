<?php

declare(strict_types=1);

namespace TradersPost\Tests;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use TradersPost\Client;
use TradersPost\Exception\ServerException;
use TradersPost\Model\CreateOrderInput;
use TradersPost\Model\ModifyOrderInput;
use TradersPost\Model\OrderSide;
use TradersPost\Model\OrderType;
use TradersPost\Model\UpdateStrategyInput;

/** A null member of an order is left out, so a repeat with its idempotency key sends the same bytes; a strategy setting keeps its null. */
final class NullMemberTest extends TestCase
{
    public function testANullMemberOfAnOrderIsSentLikeOneLeftOutAndASettingKeepsItsNull(): void
    {
        $fail = static fn (): Response => new Response(500, [], '{}');
        $http = new StubHttpClient($fail(), $fail(), $fail(), $fail());
        $client = new Client('token', httpClient: $http);
        $left = new CreateOrderInput(symbol: 'AAPL', side: OrderSide::BUY, orderType: OrderType::MARKET, quantity: '1');
        $unset = (clone $left)->setLimitPrice(null);
        $settings = (new UpdateStrategyInput())->setQuantity(null);
        $calls = [
            static fn () => $client->orders()->create('acc', $left),
            static fn () => $client->orders()->create('acc', $unset),
            static fn () => $client->orders()->modify('acc', 'ord', body: (new ModifyOrderInput())->setStopPrice(null)),
            static fn () => $client->strategies()->update('st', body: $settings),
        ];

        foreach ($calls as $call) {
            try {
                $call();
                self::fail('A 500 is an error.');
            } catch (ServerException) {
            }
        }

        $bodies = array_map(static fn ($request): string => (string) $request->getBody(), $http->requests);
        self::assertSame($bodies[0], $bodies[1]);
        self::assertStringNotContainsString('stop_price', $bodies[2]);
        self::assertStringContainsString('"quantity":null', $bodies[3]);
    }
}
