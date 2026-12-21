<?php

declare(strict_types=1);

namespace TradersPost\Internal;

use Closure;
use InvalidArgumentException;
use TradersPost\ApiException;
use TradersPost\Exception\ApiErrorException;
use TradersPost\Exception\InvalidArgumentException as InvalidArgument;
use TradersPost\Exception\TradersPostException;
use TradersPost\RequestOptions;
use TypeError;

/**
 * Runs a call of the generated client so that nothing of it escapes but `TradersPostException`: what the generated classes raise on
 * their own (an answer they cannot read, an argument they refuse, a model that is not complete) becomes one.
 *
 * @internal
 */
final class Guard
{
    private static ?RequestOptions $pending = null;

    /**
     * @template T
     *
     * @param Closure(): T $call
     *
     * @return T
     *
     * @throws TradersPostException
     */
    public static function run(Closure $call, ?RequestOptions $options = null): mixed
    {
        // The generated classes have no place for per-call options: the transport takes them, in the same turn (nothing suspends in between).
        self::$pending = $options;

        try {
            return $call();
        } catch (ApiException $e) {
            throw ApiErrorException::fromGenerated($e);
        } catch (InvalidArgumentException | TypeError $e) {
            throw new InvalidArgument($e->getMessage(), $e);
        } finally {
            self::$pending = null;
        }
    }

    /** The options of the call that is being sent, once: the transport reads them at the start of `send()`. */
    public static function take(): ?RequestOptions
    {
        $options       = self::$pending;
        self::$pending = null;

        return $options;
    }
}
