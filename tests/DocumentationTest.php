<?php

declare(strict_types=1);

namespace TradersPost\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The code a reader copies must keep working: every PHP block of the README (and of the documentation page, where this package sits in
 * the repository that has it) parses, builds each model with the named arguments its constructor has (never an array), and
 * `examples/quickstart.php` runs against the contract mock.
 */
final class DocumentationTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function documents(): iterable
    {
        yield 'README.md' => [__DIR__ . '/../README.md'];

        $page = __DIR__ . '/../../../content/docs/developer-resources/sdks-php.md';

        if (is_file($page)) {
            yield 'the documentation page' => [$page];
        }
    }

    #[DataProvider('documents')]
    public function testEveryPhpBlockParsesAndBuildsModelsWithNamedArguments(string $path): void
    {
        $blocks = self::blocks($path);
        self::assertNotSame([], $blocks);

        foreach ($blocks as $line => $code) {
            $source = str_starts_with(ltrim($code), '<?php') ? $code : "<?php\n" . $code;

            try {
                $tokens = token_get_all($source, TOKEN_PARSE);
            } catch (\ParseError $e) {
                self::fail(sprintf('%s: the PHP block at line %d does not parse: %s', basename($path), $line, $e->getMessage()));
            }

            foreach (self::constructions($tokens) as [$class, $names, $arrayStyle]) {
                self::assertFalse($arrayStyle, sprintf('%s:%d: `new %s([...])` builds a model from an array; use named arguments', basename($path), $line, $class));

                $model = 'TradersPost\\Model\\' . $class;

                if (!class_exists($model)) {
                    continue;
                }

                $parameters = array_map(static fn (\ReflectionParameter $p): string => $p->getName(), (new ReflectionClass($model))->getConstructor()?->getParameters() ?? []);

                foreach ($names as $name) {
                    self::assertContains($name, $parameters, sprintf('%s:%d: %s has no constructor argument `%s`', basename($path), $line, $class, $name));
                }
            }
        }
    }

    public function testTheQuickstartExampleRunsAgainstTheContractMock(): void
    {
        $baseUrl = getenv('CONTRACT_BASE_URL');

        if ($baseUrl === false || $baseUrl === '') {
            $this->markTestSkipped('CONTRACT_BASE_URL is not set: start `node contract/server.js` and set it to run the examples');
        }

        $before = getenv('TRADERSPOST_TOKEN');
        putenv('TRADERSPOST_TOKEN=contract-test-token');
        // the SDK reads no base URL from the environment: the harness points the example's client at the mock
        $code = (string) file_get_contents(__DIR__ . '/../examples/quickstart.php');
        $code = str_replace(['<?php', "__DIR__ . '/../vendor/autoload.php'", 'new Client()'], ['', var_export(__DIR__ . '/../vendor/autoload.php', true), 'new Client(baseUrl: ' . var_export($baseUrl, true) . ')'], $code);
        ob_start();

        try {
            eval($code);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
            putenv($before === false ? 'TRADERSPOST_TOKEN' : 'TRADERSPOST_TOKEN=' . $before);
        }

        self::assertNotSame('', trim($output), 'the example lists the strategies of the mock');
    }

    public function testEveryExampleParses(): void
    {
        $files = glob(__DIR__ . '/../examples/*.php') ?: [];
        self::assertNotSame([], $files);

        foreach ($files as $file) {
            token_get_all((string) file_get_contents($file), TOKEN_PARSE);
            $this->addToAssertionCount(1);
        }
    }

    /** @return array<int, string> the code of each ```php block, by the line it starts on */
    private static function blocks(string $path): array
    {
        $blocks = [];
        $current = null;
        $start = 0;

        foreach (explode("\n", (string) file_get_contents($path)) as $index => $line) {
            if ($current === null && preg_match('/^```php\s*$/', $line) === 1) {
                $current = [];
                $start = $index + 2;
            } elseif ($current !== null && str_starts_with($line, '```')) {
                $blocks[$start] = implode("\n", $current);
                $current = null;
            } elseif ($current !== null) {
                $current[] = $line;
            }
        }

        return $blocks;
    }

    /**
     * Each `new Name(...)` of the tokens: the class, the names of its named arguments, and whether its first argument is an array literal.
     *
     * @param list<mixed> $tokens
     *
     * @return list<array{string, list<string>, bool}>
     */
    private static function constructions(array $tokens): array
    {
        $significant = array_values(array_filter($tokens, static fn (mixed $t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $found = [];

        foreach ($significant as $i => $token) {
            if (!is_array($token) || $token[0] !== T_NEW || !isset($significant[$i + 2]) || $significant[$i + 2] !== '(') {
                continue;
            }

            $name = $significant[$i + 1];

            if (!is_array($name)) {
                continue;
            }

            $class = ltrim(substr(strrchr('\\' . $name[1], '\\') ?: $name[1], 1), '\\');
            $names = [];
            $depth = 0;
            $arrayStyle = isset($significant[$i + 3]) && $significant[$i + 3] === '[';

            for ($j = $i + 2; $j < count($significant); ++$j) {
                $t = $significant[$j];

                if ($t === '(' || $t === '[') {
                    ++$depth;
                } elseif ($t === ')' || $t === ']') {
                    if (--$depth === 0) {
                        break;
                    }
                } elseif ($depth === 1 && is_array($t) && $t[0] === T_STRING && ($significant[$j + 1] ?? null) === ':' && ($significant[$j - 1] === '(' || $significant[$j - 1] === ',')) {
                    $names[] = $t[1];
                }
            }

            $found[] = [$class, $names, $arrayStyle];
        }

        return $found;
    }
}
