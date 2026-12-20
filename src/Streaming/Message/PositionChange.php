<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

use TradersPost\Model\PositionSide;

/**
 * What a `position` frame says about one position: not the REST `Position` (it has no profit or loss and no market value, and its entry price
 * may be null) but the position after the change, with `closed` true when it is gone. The quantity of a short is negative.
 */
final class PositionChange
{
    public function __construct(
        public readonly string $symbol,
        public readonly ?string $assetClass,
        public readonly PositionSide $side,
        public readonly string $quantity,
        public readonly bool $closed,
        public readonly ?string $averageEntryPrice,
    ) {
    }

    /**
     * @param array<string, mixed> $data the `data` of a `position` frame
     *
     * @internal
     */
    public static function fromArray(array $data): ?self
    {
        $symbol = Fields::string($data, 'symbol');
        $quantity = Fields::string($data, 'quantity');
        $side = PositionSide::tryFrom(Fields::string($data, 'side') ?? '');

        if ($symbol === null || $quantity === null || $side === null) {
            return null; // a frame of a shape this version does not read: `$message->raw` still has it
        }

        return new self($symbol, Fields::string($data, 'asset_class'), $side, $quantity, ($data['closed'] ?? false) === true, Fields::string($data, 'average_entry_price'));
    }
}
