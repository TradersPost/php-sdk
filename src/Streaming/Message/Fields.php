<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

/**
 * @internal typed reads of a decoded JSON object: a field that is missing or has an unexpected shape reads as null (or empty), never as an error,
 * so a field the server adds or changes cannot crash a stream
 */
final class Fields
{
    /** @param array<string, mixed> $data */
    public static function string(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /** @param array<string, mixed> $data */
    public static function int(array $data, string $key): ?int
    {
        $value = $data[$key] ?? null;

        return is_int($value) ? $value : null;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function map(array $data, string $key): array
    {
        $value = $data[$key] ?? null;

        // a decoded JSON object already is the map: PHP turns a numeric key back into an int, so casting each key copied it for nothing
        /** @var array<string, mixed> */
        return is_array($value) ? $value : [];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array<string, mixed>>
     */
    public static function maps(array $data, string $key): array
    {
        $value = $data[$key] ?? null;
        $maps = [];

        if (!is_array($value)) {
            return $maps;
        }

        foreach ($value as $item) {
            if (is_array($item)) {
                /** @var array<string, mixed> $item */
                $maps[] = $item;
            }
        }

        return $maps;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    public static function strings(array $data, string $key): array
    {
        $value = $data[$key] ?? null;

        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }
}
