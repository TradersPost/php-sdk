<?php

declare(strict_types=1);

namespace TradersPost\Internal;

use Closure;
use InvalidArgumentException;
use Throwable;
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

    /** @var array{int, ?string}|null the status and Idempotency-Key of the write of the last call, when the API answered it with a 2xx */
    private static ?array $answered = null;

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
        self::$pending  = $options;
        self::$answered = null;

        try {
            return $call();
        } catch (ApiException $e) {
            throw self::$answered === null ? ApiErrorException::fromGenerated($e) : self::unreadable('The answer of the API could not be read.', $e);
        } catch (InvalidArgumentException | TypeError $e) {
            throw self::$answered === null ? new InvalidArgument(self::publicWords($e->getMessage()), $e) : self::unreadable('The answer of the API could not be read.', $e);
        } finally {
            self::$pending = null;
        }
    }

    /** What the generated classes refuse, naming the argument as the public method does and not the generated one. */
    private static function publicWords(string $message): string
    {
        $camel = static fn (string $name): string => lcfirst(str_replace('_', '', ucwords($name, '_')));

        return preg_replace_callback_array([
            '/^invalid value for "?\$?(\w+)"? when calling [\w.]+?, /' => static fn (array $found): string => $camel($found[1]) . ' ',
            '/^Missing the required parameter \$(\w+) when calling [\w.]+$/' => static fn (array $found): string => $camel($found[1]) . ' is required.',
        ], $message) ?? $message;
    }

    /** The transport notes a 2xx to a write: what goes wrong with its answer from here on leaves the outcome unknown. */
    public static function answered(int $status, ?string $idempotencyKey): void
    {
        self::$answered = [$status, $idempotencyKey];
    }

    /** The exception for an answer of the last call that is not what it should be. */
    public static function unreadable(string $message, ?Throwable $previous = null): TradersPostException
    {
        if (self::$answered === null) {
            return new TradersPostException($message, $previous);
        }

        [$status, $key] = self::$answered;

        return new ApiErrorException($message, $status, previous: $previous, idempotencyKey: $key, outcomeUnknown: true);
    }

    /** The options of the call that is being sent, once: the transport reads them at the start of `send()`. */
    public static function take(): ?RequestOptions
    {
        $options       = self::$pending;
        self::$pending = null;

        return $options;
    }
}
