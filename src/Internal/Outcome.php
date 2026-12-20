<?php

declare(strict_types=1);

namespace TradersPost\Internal;

use TradersPost\Exception\TradersPostException;

/**
 * Unwraps what a write answers: the generated client returns the result of a call or the preview of a dry run, and the public
 * methods ask for one of them, so any other answer is an error.
 *
 * @internal
 */
final class Outcome
{
    /**
     * The model a call answered: the generated method may also answer a `Problem`, which the transport turns into an exception first.
     *
     * @template M of object
     *
     * @param class-string<M> $class
     *
     * @return M
     *
     * @throws TradersPostException when the answer is not that model
     */
    public static function model(mixed $answer, string $class): object
    {
        if (! $answer instanceof $class) {
            throw new TradersPostException('The API answered something else than the ' . $class . ' it should have.');
        }

        return $answer;
    }

    /**
     * @template R of object
     *
     * @param class-string    $class  the written variant of the answer
     * @param class-string<R> $result the model of its result
     *
     * @return R
     *
     * @throws TradersPostException when the API answered the other variant
     */
    public static function result(mixed $outcome, string $class, string $result): object
    {
        if (! $outcome instanceof $class) {
            throw new TradersPostException('The API answered a preview where it should have written the change.');
        }

        return self::member($outcome, 'getResult', $result);
    }

    /**
     * @template P of object
     *
     * @param class-string    $class   the previewed variant of the answer
     * @param class-string<P> $preview the model of its preview
     *
     * @return P
     *
     * @throws TradersPostException when the API answered the other variant
     */
    public static function preview(mixed $outcome, string $class, string $preview): object
    {
        if (! $outcome instanceof $class) {
            throw new TradersPostException('The API changed something where it should only have previewed the change.');
        }

        return self::member($outcome, 'getPreview', $preview);
    }

    /**
     * @template M of object
     *
     * @param class-string<M> $class
     *
     * @return M
     */
    private static function member(object $outcome, string $getter, string $class): object
    {
        $value = $outcome->{$getter}();

        if (! $value instanceof $class) {
            throw new TradersPostException('The API answered something else than the ' . $class . ' it should have.');
        }

        return $value;
    }
}
