<?php

declare(strict_types=1);

namespace TradersPost\Internal;

/**
 * A secret an object holds, sealed with a key of this process: no `print_r`, `var_export`, array cast or dumper that reads properties
 * shows it. Two that hold the same secret are equal (`==`) and two that hold different ones are not, and a copy of the holder, deep or
 * not, keeps the secret. `serialize()` writes the secret itself, so that it can be read in another process.
 *
 * @internal
 */
final class Hidden
{
    private static ?string $key = null;

    private string $mark;
    private string $sealed;

    private function __construct()
    {
    }

    public static function of(#[\SensitiveParameter] string $secret): self
    {
        $hidden = new self();
        $hidden->seal($secret);

        return $hidden;
    }

    public function reveal(): string
    {
        return $this->sealed ^ self::stream($this->mark, strlen($this->sealed));
    }

    /** The value itself for a `Hidden`, anything else as it is. */
    public static function shown(#[\SensitiveParameter] mixed $value): mixed
    {
        return $value instanceof self ? $value->reveal() : $value;
    }

    /** @return array{secret: string} */
    public function __serialize(): array
    {
        return ['secret' => $this->reveal()];
    }

    /** @param array{secret: string} $data */
    public function __unserialize(#[\SensitiveParameter] array $data): void
    {
        $this->seal($data['secret']);
    }

    private function seal(#[\SensitiveParameter] string $secret): void
    {
        $this->mark   = hash_hmac('sha256', $secret, self::key(), true);
        $this->sealed = $secret ^ self::stream($this->mark, strlen($secret));
    }

    /** As many bytes as asked for, which follow from the key and the mark alone. */
    private static function stream(string $mark, int $length): string
    {
        $stream = '';

        for ($block = 0; strlen($stream) < $length; ++$block) {
            $stream .= hash_hmac('sha256', $mark . $block, self::key(), true);
        }

        return substr($stream, 0, $length);
    }

    private static function key(): string
    {
        return self::$key ??= random_bytes(32);
    }
}
