<?php

declare(strict_types=1);

namespace TradersPost\Tests\Streaming;

use PHPUnit\Framework\TestCase;
use TradersPost\Model\OrderStatus;
use TradersPost\Model\PositionSide;
use TradersPost\Streaming\Endpoint;
use TradersPost\Streaming\Message\AccessChanged;
use TradersPost\Streaming\Message\AccountStatus;
use TradersPost\Streaming\Message\ErrorMessage;
use TradersPost\Streaming\Message\Hello;
use TradersPost\Streaming\Message\Message;
use TradersPost\Streaming\Message\MessageFactory;
use TradersPost\Streaming\Message\OrderEvent;
use TradersPost\Streaming\Message\PositionEvent;
use TradersPost\Streaming\Message\Quote;
use TradersPost\Streaming\Message\Snapshot;
use TradersPost\Streaming\Message\Subscribed;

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
        self::assertSame(OrderStatus::UNRECOGNIZED, $future->toOrder()?->getStatus());
        self::assertSame('a_status_of_next_year', $future->order()['status'], 'the raw value is still in the frame');
    }

    public function testAPositionFrameIsAPositionChange(): void
    {
        $message = MessageFactory::make(Endpoint::Trading, ['type' => 'position', 'ts' => '2026-01-02T15:04:05.482Z', 'subscriptions' => ['sub_2'], 'stream' => 'positions', 'seq' => 18, 'data' => ['symbol' => 'TSLA', 'asset_class' => 'us_equity', 'side' => 'short', 'quantity' => '-5', 'closed' => false, 'average_entry_price' => '248.1']] + self::SOURCE);

        self::assertInstanceOf(PositionEvent::class, $message);
        $position = $message->toPosition();
        self::assertNotNull($position);
        self::assertSame('TSLA', $position->symbol);
        self::assertSame(PositionSide::SHORT, $position->side);
        self::assertSame('-5', $position->quantity);
        self::assertSame('248.1', $position->averageEntryPrice);
        self::assertFalse($position->closed);
        self::assertFalse($message->closed());
    }

    /**
     * The real gateway frames every SDK is tested against: `fixtures/real-frames.json` is the same file in each, copied from `contract/real-frames.json`.
     * Each entry has the `frame`, its `endpoint` and the facts every SDK asserts about it (`expect`).
     *
     * @return list<array{name: string, endpoint: string, frame: array<string, mixed>, expect: array<string, mixed>}>
     */
    public static function sharedFrames(): array
    {
        /** @var array{frames: list<array{name: string, endpoint: string, frame: array<string, mixed>, expect: array<string, mixed>}>} $document */
        $document = json_decode((string) file_get_contents(__DIR__ . '/fixtures/real-frames.json'), true, 512, JSON_THROW_ON_ERROR);

        return $document['frames'];
    }

    /** @return list<array<string, mixed>> */
    public static function realFrames(): array
    {
        return array_map(static fn (array $entry): array => $entry['frame'], self::sharedFrames());
    }

    /**
     * What a typed message says, in the words of the shared expectations (the wire's names, the same list in every SDK).
     *
     * @return array<string, mixed>
     */
    public static function factsOf(Message $message): array
    {
        $facts = match (true) {
            $message instanceof Hello => ['heartbeat_interval_ms' => $message->heartbeatIntervalMs(), 'accounts' => count($message->accounts())],
            $message instanceof Subscribed => ['subscription_id' => $message->subscriptionId()],
            $message instanceof Snapshot => [
                'stream' => $message->stream(), 'seq' => $message->seq(), 'reason' => $message->reason(), 'part' => $message->part(), 'parts' => $message->parts(),
                'items' => count($message->items()),
                'symbol' => $message->stream() === 'orders' ? $message->orders()[0]->getSymbol() : $message->positions()[0]->getSymbol(),
            ],
            $message instanceof OrderEvent => [
                'event' => $message->event(), 'seq' => $message->seq(), 'id' => $message->orderId(), 'status' => $message->toOrder()?->getStatus()?->value,
                'symbol' => $message->toOrder()?->getSymbol(), 'quantity' => $message->toOrder()?->getQuantity(), 'filled_quantity' => $message->toOrder()?->getFilledQuantity(),
                'fill_price' => $message->fill()['price'] ?? null,
            ],
            $message instanceof PositionEvent => [
                'seq' => $message->seq(), 'symbol' => $message->toPosition()?->symbol, 'side' => $message->toPosition()?->side->value, 'closed' => $message->closed(),
                'quantity' => $message->toPosition()?->quantity, 'average_entry_price' => $message->toPosition()?->averageEntryPrice,
            ],
            $message instanceof Quote => ['symbol' => $message->symbol(), 'bid' => $message->bid(), 'ask' => $message->ask(), 'broker_slug' => $message->source()['broker_slug'] ?? null],
            $message instanceof AccountStatus => ['state' => $message->state(), 'channel' => $message->channel()],
            $message instanceof ErrorMessage => ['code' => $message->code(), 'message' => $message->message()],
            default => self::fail('a real frame was read as ' . $message::class),
        };
        $facts = ['type' => $message->type()] + $facts;
        ksort($facts);

        return $facts;
    }

    public function testEveryRealFrameIsReadAsItsOwnTypeWithTheFactsEverySdkAsserts(): void
    {
        foreach (self::sharedFrames() as $entry) {
            $message = MessageFactory::make($entry['endpoint'] === 'market' ? Endpoint::Market : Endpoint::Trading, $entry['frame']);
            $expect = $entry['expect'];
            ksort($expect);

            self::assertSame($expect, self::factsOf($message), $entry['name']);

            if ($message instanceof OrderEvent) {
                self::assertNotSame(OrderStatus::UNRECOGNIZED, $message->toOrder()?->getStatus());
                self::assertSame($entry['frame']['connection_account_id'], $message->connectionAccountId());
                self::assertSame($entry['frame']['data']['limit_price'], $message->toOrder()->getLimitPrice());
            }
        }
    }

    public function testTheGrantVersionOfAChangeOfAccessIsTheIntegerTheGatewaySends(): void
    {
        $message = MessageFactory::make(Endpoint::Trading, ['type' => 'access.changed', 'ts' => '2026-01-02T15:04:05.482Z', 'added' => [], 'removed' => [], 'grant_version' => 7]);

        self::assertInstanceOf(AccessChanged::class, $message);
        self::assertSame(7, $message->grantVersion());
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
