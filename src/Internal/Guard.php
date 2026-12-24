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
    /** The call being made, until the transport takes it. */
    private static ?CallState $pending = null;

    /** The call that returned last, for `unreadable()`: what reads its answer runs as soon as it returns. */
    private static ?CallState $returned = null;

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
        // The generated classes have no place for per-call state: the transport takes it, in the same turn (nothing suspends in between).
        // It then stays with this call, whatever other calls are answered while it waits.
        self::$pending = $state = new CallState($options);

        try {
            $result         = self::answered($call, $state);
            self::$returned = $state;

            return $result;
        } catch (Throwable $e) {
            // The one way out of a call: the frames of the caller's HTTP client, its `onResponse` and ours hold the request, and so the
            // token. Whatever leaves keeps its class, identity and message, and loses the arguments of its trace, the whole chain.
            Traces::withoutArguments($e);

            throw $e;
        } finally {
            self::$pending = null;
        }
    }

    /**
     * @template T
     *
     * @param Closure(): T $call
     *
     * @return T
     *
     * @throws Throwable
     */
    private static function answered(Closure $call, CallState $pending): mixed
    {
        try {
            return $call();
        } catch (CallbackFailure $e) {
            throw $e->thrown; // the caller's own: never read as something the SDK refused or could not read
        } catch (ApiException $e) {
            throw $pending->answer === null ? ApiErrorException::fromGenerated($e) : self::unreadableAnswer($pending, 'The answer of the API could not be read.', $e);
        } catch (TradersPostException $e) {
            throw $e;
        } catch (Throwable $e) {
            // after a 2xx, anything the generated classes throw is an answer they cannot read, a plain `Error` too
            if ($pending->answer !== null) {
                throw self::unreadableAnswer($pending, 'The answer of the API could not be read.', $e);
            }

            throw $e instanceof InvalidArgumentException || $e instanceof TypeError ? new InvalidArgument(self::publicWords($e->getMessage()), $e) : $e;
        }
    }

    /** What the generated classes refuse, naming the argument as the public method does and not the generated one. */
    private static function publicWords(string $message): string
    {
        $camel = static fn (string $name): string => lcfirst(str_replace('_', '', ucwords($name, '_')));

        return preg_replace_callback_array([
            '/^".*" is not valid header value\.?$/s' => static fn (): string => 'A header value holds a character that cannot be sent.',
            '/^invalid value for "?\$?(\w+)"? when calling [\w.]+?, /' => static fn (array $found): string => $camel($found[1]) . ' ',
            '/^Missing the required parameter \$(\w+) when calling [\w.]+$/' => static fn (array $found): string => $camel($found[1]) . ' is required.',
        ], $message) ?? $message;
    }

    /** The exception for an answer of the last call that is not what it should be. */
    public static function unreadable(string $message): TradersPostException
    {
        return self::unreadableAnswer(self::$returned, $message);
    }

    /** The call that is being sent, once: the transport takes it at the start of `send()`. */
    public static function take(): ?CallState
    {
        $state         = self::$pending;
        self::$pending = null;

        return $state;
    }

    private static function unreadableAnswer(#[\SensitiveParameter] ?CallState $state, string $message, #[\SensitiveParameter] ?Throwable $previous = null): TradersPostException
    {
        $answer = $state?->answer;

        if ($answer === null) {
            return new TradersPostException($message, $previous);
        }

        $id = $answer->getHeaderLine('X-Request-Id');

        // without a body, the answer is of an operation that holds a secret: what a parser said of it may quote it, so it is not chained
        if ($state->body === null) {
            $message .= Transport::LEFT_OUT;
            $previous = null;
        }

        return new ApiErrorException($message, $answer->getStatusCode(), requestId: $id === '' ? null : $id, headers: $answer->getHeaders(), previous: $previous, body: $state->body ?? '', idempotencyKey: $state->idempotencyKey, outcomeUnknown: $state->applied);
    }
}
