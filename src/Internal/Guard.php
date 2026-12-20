<?php

declare(strict_types=1);

namespace TradersPost\Internal;

use Closure;
use InvalidArgumentException;
use TradersPost\ApiException;
use TradersPost\Exception\TradersPostException;
use TypeError;

/**
 * Runs a call of the generated client so that nothing of it escapes but `TradersPostException`: what the generated classes raise on
 * their own (an answer they cannot read, an argument they refuse, a model that is not complete) becomes one.
 *
 * @internal
 */
final class Guard
{
    /**
     * @template T
     *
     * @param Closure(): T $call
     *
     * @return T
     *
     * @throws TradersPostException
     */
    public static function run(Closure $call): mixed
    {
        try {
            return $call();
        } catch (ApiException $e) {
            throw TradersPostException::fromGenerated($e);
        } catch (InvalidArgumentException | TypeError $e) {
            throw TradersPostException::fromClient($e);
        }
    }
}
