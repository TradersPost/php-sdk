<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

use InvalidArgumentException;
use TradersPost\Model\Order;
use TradersPost\Model\Position;
use TradersPost\ObjectSerializer;
use TypeError;

/**
 * The models of the REST API, read from the data of a frame. A frame carries the members of the REST shape, so `Order` and `Position` read
 * it as they read an answer: decimals stay strings, a status the SDK does not know is the enum's `UNKNOWN_DEFAULT_OPEN_API` case, and a
 * member the model has no field for is ignored (it is still in `$message->raw`).
 *
 * @internal
 */
final class Typed
{
    /** @param array<string, mixed> $data */
    public static function order(array $data): ?Order
    {
        $model = self::read($data, Order::class);

        return $model instanceof Order ? $model : null;
    }

    /** @param array<string, mixed> $data */
    public static function position(array $data): ?Position
    {
        $model = self::read($data, Position::class);

        return $model instanceof Position ? $model : null;
    }

    /**
     * @param array<string, mixed> $data
     * @param class-string         $class
     */
    private static function read(array $data, string $class): ?object
    {
        if ($data === []) {
            return null;
        }

        try {
            $object = json_decode(json_encode($data, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
            $model = ObjectSerializer::deserialize($object, $class);
        } catch (InvalidArgumentException | TypeError | \JsonException) {
            return null; // a frame of a shape this version does not read: `$message->raw` still has it
        }

        return is_object($model) ? $model : null;
    }
}
