<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

use TradersPost\Model\Order;

/** An order changed: the complete order after the change. */
final class OrderEvent extends AccountMessage
{
    /** What happened: `created`, `updated`, `partially_filled`, `filled`, `canceled`, `rejected`, `expired` or `replaced` (a new value reads as it is). */
    public function event(): ?string
    {
        return Fields::string($this->raw, 'event');
    }

    /** Rises by one for each account and stream on a socket; a gap means a missed event: the stream does not resync by itself. */
    public function seq(): ?int
    {
        return Fields::int($this->raw, 'seq');
    }

    /** @return list<string> */
    public function subscriptions(): array
    {
        return Fields::strings($this->raw, 'subscriptions');
    }

    /** The broker's id of the order. */
    public function orderId(): ?string
    {
        return Fields::string($this->order(), 'id');
    }

    /**
     * The order, in the shape REST uses.
     *
     * @return array<string, mixed>
     */
    public function order(): array
    {
        return Fields::map($this->raw, 'data');
    }

    /** The order as the model `orders()->get()` returns (`getStatus()` is an `OrderStatus`), or null for a frame of another shape. */
    public function toOrder(): ?Order
    {
        return Typed::order($this->order());
    }

    /**
     * The execution that caused the change, on `partially_filled` and `filled`.
     *
     * @return array<string, mixed>|null
     */
    public function fill(): ?array
    {
        $fill = Fields::map($this->raw, 'fill');

        return $fill === [] ? null : $fill;
    }
}
