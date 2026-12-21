<?php

declare(strict_types=1);

namespace TradersPost\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The package follows PSR-4 to the letter, so an autoloader, a classmap dump (`composer dump-autoload --optimize --strict-psr`), an IDE
 * and a static analyser all find a type from its name alone: every file below `src/` declares exactly one class, interface, enum or
 * trait, the file is named for it, and its namespace is the root namespace plus the directory the file sits in.
 */
final class Psr4Test extends TestCase
{
    private const NAMESPACE = 'TradersPost';

    /** @return iterable<string, array{string}> */
    public static function files(): iterable
    {
        $root  = (string) realpath(__DIR__ . '/../src');
        $paths = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $paths[] = $file->getPathname();
            }
        }

        sort($paths);

        foreach ($paths as $path) {
            yield substr($path, strlen($root) + 1) => [$path];
        }
    }

    public function testThereAreFilesToCheck(): void
    {
        $count = iterator_count(self::files());

        self::assertGreaterThan(30, $count);
    }

    #[DataProvider('files')]
    public function testTheFileDeclaresOneTypeNamedForItInTheNamespaceItsDirectoryNames(string $path): void
    {
        $root     = (string) realpath(__DIR__ . '/../src');
        $relative = substr($path, strlen($root) + 1);
        $expected = self::NAMESPACE . (dirname($relative) === '.' ? '' : '\\' . str_replace('/', '\\', dirname($relative)));

        $namespace = '';
        $types     = [];
        $tokens    = token_get_all((string) file_get_contents($path), TOKEN_PARSE);

        foreach ($tokens as $index => $token) {
            if (! is_array($token)) {
                continue;
            }

            if ($token[0] === T_NAMESPACE) {
                $namespace = self::nameAt($tokens, $index + 1);

                continue;
            }

            if (in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
                $previous = self::before($tokens, $index);

                // `Foo::class` and an anonymous `new class` are not declarations.
                if ($previous === '::' || $previous === 'new') {
                    continue;
                }

                $types[] = self::nameAt($tokens, $index + 1);
            }
        }

        self::assertSame([basename($relative, '.php')], $types, $relative . ' declares one type, named for the file');
        self::assertSame($expected, $namespace, $relative . ' is in the namespace its directory names');
    }

    /** @param list<array{int, string, int}|string> $tokens */
    private static function nameAt(array $tokens, int $from): string
    {
        $name = '';

        for ($i = $from, $count = count($tokens); $i < $count; ++$i) {
            $token = $tokens[$i];

            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                if ($name !== '') {
                    break;
                }

                continue;
            }

            if (is_array($token) && in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NS_SEPARATOR], true)) {
                $name .= $token[1];

                continue;
            }

            break;
        }

        return $name;
    }

    /** @param list<array{int, string, int}|string> $tokens */
    private static function before(array $tokens, int $index): string
    {
        for ($i = $index - 1; $i >= 0; --$i) {
            $token = $tokens[$i];

            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return is_array($token) ? $token[1] : $token;
        }

        return '';
    }
}
