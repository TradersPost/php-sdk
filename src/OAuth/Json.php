<?php

declare(strict_types=1);

namespace TradersPost\OAuth;

/**
 * Typed reads of a decoded JSON answer: a field of the wrong type counts as absent.
 *
 * @internal
 */
final class Json
{
    /** @param array<array-key, mixed> $data */
    public static function string(#[\SensitiveParameter] array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return list<string>
     */
    public static function strings(#[\SensitiveParameter] array $data, string $key): array
    {
        $value = $data[$key] ?? null;

        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    /**
     * An integer, a float or a numeric string as an integer (cut to the range of one), 0 for anything else.
     *
     * @param array<array-key, mixed> $data
     */
    public static function int(#[\SensitiveParameter] array $data, string $key): int
    {
        $number = self::number($data, $key);

        return $number === null ? 0 : (int) max(min($number, 9.0e18), -9.0e18);
    }

    /**
     * A number that is an integer, a float or a numeric string, null for anything else (absent, null, another type, NaN or infinite).
     *
     * @param array<array-key, mixed> $data
     */
    public static function number(#[\SensitiveParameter] array $data, string $key): ?float
    {
        $value = $data[$key] ?? null;

        if (is_string($value) && ! is_numeric($value)) {
            return null;
        }

        if (! is_int($value) && ! is_float($value) && ! is_string($value)) {
            return null;
        }

        $number = (float) $value;

        return is_nan($number) || is_infinite($number) ? null : $number;
    }
}
