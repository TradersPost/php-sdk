<?php

declare(strict_types=1);

namespace TradersPost\Tests;

use Throwable;

/** Everything a log or an error reporter could print of a value. */
final class Dumps
{
    /** For an exception: itself, every previous one, and the arguments of their traces. Else what `print_r`, `var_dump` and `var_export` show. */
    public static function of(mixed $value): string
    {
        if (! $value instanceof Throwable) {
            ob_start();
            var_dump($value);

            return print_r($value, true) . ob_get_clean() . @var_export($value, true);
        }

        $out  = '';
        $seen = [];

        for ($e = $value; $e !== null; $e = $e->getPrevious()) {
            $out .= (string) $e;
            self::walk((array) $e, $seen, $out, 0);

            foreach ($e->getTrace() as $frame) {
                self::walk($frame['args'] ?? [], $seen, $out, 0);
            }
        }

        return $out;
    }

    /**
     * Every string within a few levels, as a dumper with a depth limit finds them. The event loop and the test's own doubles are left
     * out: the gateway of a test runs in this process and holds what it was sent.
     *
     * @param array<int, true> $seen
     */
    private static function walk(mixed $value, array &$seen, string &$out, int $depth): void
    {
        if (is_string($value)) {
            $out .= $value . "\n";
        }

        if ($depth > 5 || (! is_array($value) && ! is_object($value))) {
            return;
        }

        if (is_object($value)) {
            if (isset($seen[spl_object_id($value)]) || preg_match('/^(Revolt\\\\|TradersPost\\\\Tests\\\\|PHPUnit\\\\|Closure$)/', $value::class) === 1) {
                return;
            }

            $seen[spl_object_id($value)] = true;
            $value                       = method_exists($value, '__debugInfo') ? $value->__debugInfo() : (array) $value;
        }

        foreach ($value as $key => $item) {
            $out .= $key . "\n";
            self::walk($item, $seen, $out, $depth + 1);
        }
    }
}
