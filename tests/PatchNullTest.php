<?php

declare(strict_types=1);

namespace TradersPost\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TradersPost\Model\UpdateStrategyInput;
use TradersPost\Model\UpdateSubscriptionInput;
use TradersPost\Model\UpdateTradeInput;
use TradersPost\ObjectSerializer;

/** In a change, every setting that can be cleared is cleared by a null named argument and kept by one left out. */
final class PatchNullTest extends TestCase
{
    /** @return iterable<string, array{class-string<\TradersPost\Model\ModelInterface>}> */
    public static function updates(): iterable
    {
        yield 'strategy' => [UpdateStrategyInput::class];
        yield 'subscription' => [UpdateSubscriptionInput::class];
        yield 'trade' => [UpdateTradeInput::class];
    }

    /** @param class-string<\TradersPost\Model\ModelInterface> $class */
    #[DataProvider('updates')]
    public function testEveryNullableFieldIsClearedByNullAndKeptWhenLeftOut(string $class): void
    {
        $this->assertSame([], self::sent(new $class()));
        $fields = 0;

        foreach ($class::openAPITypes() as $field => $type) {
            if (! $class::isNullable($field)) {
                continue;
            }

            ++$fields;
            $argument = lcfirst(str_replace('_', '', ucwords($field, '_')));
            $value    = self::valueFor($class, $field, $type);

            $this->assertSame([$field => null], self::sent(new $class(...[$argument => null])), $field . ' null');
            $this->assertSame([$field => $value instanceof \BackedEnum ? $value->value : $value], self::sent(new $class(...[$argument => $value])), $field . ' value');
            $read = ObjectSerializer::deserialize((object) [$field => null], $class);
            $this->assertIsObject($read);
            $this->assertSame([$field => null], self::sent($read), $field . ' read and written back');
        }

        $this->assertGreaterThan(50, $fields);
    }

    /** @param class-string<\TradersPost\Model\ModelInterface> $class */
    private static function valueFor(string $class, string $field, string $type): mixed
    {
        if (enum_exists($type)) {
            return $type::cases()[0];
        }

        $candidates = match ($type) {
            'bool'  => [true],
            'int'   => [1, 5, 100, 1000],
            'float' => [1.0],
            default => ['1', '09:30', '2026-01-02', 'a', '3f2504e0-4f89-11d3-9a0c-0305e82c3301', []],
        };

        foreach ($candidates as $value) {
            try {
                new $class(...[lcfirst(str_replace('_', '', ucwords($field, '_'))) => $value]);

                return $value;
            } catch (\InvalidArgumentException|\TypeError) {
            }
        }

        self::fail('No value for ' . $field . ' of type ' . $type);
    }

    private static function sent(object $input): mixed
    {
        return (array) ObjectSerializer::sanitizeForSerialization($input);
    }
}
