<?php

declare(strict_types=1);

namespace TradersPost\Internal;

use RuntimeException;
use Throwable;

/**
 * What an `onResponse` callback threw, on its way through the generated client, which would turn a transport's exception into its own.
 * `Guard::run()` raises the throwable itself again.
 *
 * @internal
 */
final class CallbackFailure extends RuntimeException
{
    public function __construct(public readonly Throwable $thrown)
    {
        parent::__construct($thrown->getMessage(), previous: $thrown);
    }
}
