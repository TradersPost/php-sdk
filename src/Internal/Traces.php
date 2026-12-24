<?php

declare(strict_types=1);

namespace TradersPost\Internal;

use Error;
use Exception;
use ReflectionProperty;
use Throwable;

/**
 * In a fiber, the trace of an exception records what the fiber was last resumed with: an HTTP library's response or exception, which
 * holds the request and so the token, the ticket or the secret of its body, or a value the caller's own code waited for. The frames of
 * the event loop keep their names and lose their arguments, in the exception and in every one behind it.
 *
 * @internal
 */
final class Traces
{
    private const RESUMING = '/^(Fiber$|Revolt\\\\|Amp\\\\)/';

    public static function withoutResumedValues(#[\SensitiveParameter] Throwable $error): void
    {
        self::stripChain($error, self::RESUMING);
    }

    /**
     * For what leaves a call that the caller's HTTP client or callback was part of: every frame of every exception of the chain loses its
     * arguments, since their frames hold the request.
     */
    public static function withoutArguments(#[\SensitiveParameter] Throwable $error): void
    {
        self::stripChain($error, null);
    }

    /** @param string|null $frames as `strip()` */
    private static function stripChain(#[\SensitiveParameter] Throwable $error, ?string $frames): void
    {
        $seen = [];

        for ($one = $error; $one !== null && ! isset($seen[spl_object_id($one)]); $one = $one->getPrevious()) {
            $seen[spl_object_id($one)] = true;
            self::strip($one, $frames);
        }
    }

    /** @param string|null $frames the frames that lose their arguments, by class or function; all when null */
    private static function strip(#[\SensitiveParameter] Throwable $error, ?string $frames): void
    {
        $trace   = $error->getTrace();
        $changed = false;

        foreach ($trace as $i => $frame) {
            if (isset($frame['args']) && ($frames === null || preg_match($frames, $frame['class'] ?? $frame['function']) === 1)) {
                unset($trace[$i]['args']);
                $changed = true;
            }
        }

        if ($changed) {
            (new ReflectionProperty($error instanceof Error ? Error::class : Exception::class, 'trace'))->setValue($error, $trace);
        }
    }
}
