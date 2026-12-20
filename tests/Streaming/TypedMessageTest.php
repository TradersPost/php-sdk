<?php

declare(strict_types=1);

namespace TradersPost\Tests\Streaming;

use PHPUnit\Framework\TestCase;
use TradersPost\Model\OrderStatus;
use TradersPost\Model\PositionSide;
use TradersPost\Streaming\Endpoint;
use TradersPost\Streaming\Message\MessageFactory;
use TradersPost\Streaming\Message\OrderEvent;
use TradersPost\Streaming\Message\PositionEvent;
use TradersPost\Streaming\Message\Snapshot;

/** The frames of the streaming guide, read as the models of the REST API. */
final class TypedMessageTest extends TestCase
{
    private const SOURCE = ['connection_account_id' => '5d1a7c93-0b8e-4a26-b7f4-6e3c9d02a148', 'mode' => 'paper', 'broker_slug' => 'alpaca', 'platform_broker_slug' => 'alpaca'];

    /** @return array<string, mixed> */
    private static function order(string $status = 'filled'): array
    {
        return ['id' => 'ord_8c41', 'symbol' => 'AAPL', 'asset_class' => 'us_equity', 'side' => 'buy', 'instruction' => 'buy', 'type' => 'limit', 'status' => $status, 'quantity' => '10', 'filled_quantity' => '10', 'limit_price' => '190.5', 'average_fill_price' => '190.45', 'time_in_force' => 'day', 'extended_hours' => false, 'order_class' => 'simple', 'created_at' => '2026-01-02T15:04:05Z', 'legs' => []];
    }

    public function testAnOrderFrameIsTheOrderModelAndAStatusItDoesNotKnowIsKept(): void
    {
        $frame = ['type' => 'order', 'ts' => '2026-01-02T15:04:05.482Z', 'subscriptions' => ['sub_2'], 'stream' => 'orders', 'seq' => 42, 'event' => 'filled', 'data' => self::order(), 'fill' => ['execution_id' => 'exe_5521', 'quantity' => '10', 'price' => '190.45']] + self::SOURCE;
        $message = MessageFactory::make(Endpoint::Trading, $frame);

        self::assertInstanceOf(OrderEvent::class, $message);
        $order = $message->toOrder();
        self::assertNotNull($order);
        self::assertSame('ord_8c41', $order->getId());
        self::assertSame(OrderStatus::FILLED, $order->getStatus());
        self::assertSame('10', $order->getFilledQuantity());
        self::assertSame('190.45', $order->getAverageFillPrice());
        self::assertSame('exe_5521', $message->fill()['execution_id'] ?? null);

        $future = MessageFactory::make(Endpoint::Trading, ['data' => self::order('a_status_of_next_year')] + $frame);
        self::assertInstanceOf(OrderEvent::class, $future);
        self::assertSame(OrderStatus::UNKNOWN_DEFAULT_OPEN_API, $future->toOrder()?->getStatus());
        self::assertSame('a_status_of_next_year', $future->order()['status'], 'the raw value is still in the frame');
    }

    public function testAPositionFrameIsThePositionModel(): void
    {
        $message = MessageFactory::make(Endpoint::Trading, ['type' => 'position', 'ts' => '2026-01-02T15:04:05.482Z', 'subscriptions' => ['sub_2'], 'stream' => 'positions', 'seq' => 18, 'data' => ['symbol' => 'TSLA', 'asset_class' => 'us_equity', 'side' => 'short', 'quantity' => '-5', 'closed' => false, 'average_entry_price' => '248.1']] + self::SOURCE);

        self::assertInstanceOf(PositionEvent::class, $message);
        $position = $message->toPosition();
        self::assertNotNull($position);
        self::assertSame('TSLA', $position->getSymbol());
        self::assertSame(PositionSide::SHORT, $position->getSide());
        self::assertSame('-5', $position->getQuantity());
        self::assertSame('248.1', $position->getAverageEntryPrice());
        self::assertFalse($message->closed());
    }

    public function testSnapshotsHoldTheModelsOfTheirStream(): void
    {
        $orders = MessageFactory::make(Endpoint::Trading, ['type' => 'snapshot', 'subscription_id' => 'sub_2', 'stream' => 'orders', 'seq' => 41, 'as_of' => '2026-01-02T15:04:05.482Z', 'reason' => 'subscribe', 'part' => 1, 'parts' => 1, 'data' => [self::order('new'), self::order()]] + self::SOURCE);
        $positions = MessageFactory::make(Endpoint::Trading, ['type' => 'snapshot', 'subscription_id' => 'sub_2', 'stream' => 'positions', 'seq' => 16, 'as_of' => '2026-01-02T15:04:05.482Z', 'reason' => 'subscribe', 'part' => 1, 'parts' => 1, 'data' => [['symbol' => 'AAPL', 'asset_class' => 'us_equity', 'side' => 'long', 'quantity' => '10', 'closed' => false, 'average_entry_price' => '190.45']]] + self::SOURCE);

        self::assertInstanceOf(Snapshot::class, $orders);
        self::assertInstanceOf(Snapshot::class, $positions);
        self::assertSame([OrderStatus::_NEW, OrderStatus::FILLED], array_map(static fn ($o) => $o->getStatus(), $orders->orders()));
        self::assertSame([], $orders->positions());
        self::assertSame(['AAPL'], array_map(static fn ($p) => $p->getSymbol(), $positions->positions()));
        self::assertSame([], $positions->orders());
    }
}
