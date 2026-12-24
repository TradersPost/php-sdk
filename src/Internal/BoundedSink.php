<?php

declare(strict_types=1);

namespace TradersPost\Internal;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use Psr\Http\Message\StreamInterface;

/**
 * Where the curl handler of the OAuth helpers writes an answer: it takes no more than the limit, and refuses the write that goes past it
 * (a write that takes fewer bytes than it was given stops the transfer), so that an endless answer is cut and not kept in memory.
 *
 * @internal
 */
final class BoundedSink implements StreamInterface
{
    use StreamDecoratorTrait;

    private StreamInterface $stream;
    private int $written = 0;
    private bool $overflowed = false;

    public function __construct(StreamInterface $stream, private readonly int $limit)
    {
        $this->stream = $stream;
    }

    public function write(#[\SensitiveParameter] string $string): int
    {
        if ($this->written + strlen($string) > $this->limit) {
            $this->overflowed = true;

            return 0;
        }

        $this->written += strlen($string);

        return $this->stream->write($string);
    }

    /** Whether the answer went past the limit and was cut. */
    public function overflowed(): bool
    {
        return $this->overflowed;
    }
}
