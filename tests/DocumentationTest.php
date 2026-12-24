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
                $model = 'TradersPost\\Model\\' . $class;

                if (!class_exists($model)) {
                    continue; // not a model of this package (a Guzzle client takes an array of options)
                }

                self::assertFalse($arrayStyle, sprintf('%s:%d: `new %s([...])` builds a model from an array; use named arguments', basename($path), $line, $class));

                $parameters = array_map(static fn (\ReflectionParameter $p): string => $p->getName(), (new ReflectionClass($model))->getConstructor()?->getParameters() ?? []);

                foreach ($names as $name) {
                    self::assertContains($name, $parameters, sprintf('%s:%d: %s has no constructor argument `%s`', basename($path), $line, $class, $name));
                }
            }
        }
    }

    public function testTheQuickstartExampleRunsAgainstTheContractMock(): void
    {
        self::assertNotSame('', trim(self::runExample('quickstart.php')), 'the example lists the strategies of the mock');
    }

    public function testTheDryRunExampleListsStrategiesAndPreviewsAnOrderAgainstTheContractMock(): void
    {
        $output = self::runExample('dry-run-order.php', ['TRADERSPOST_CONNECTION_ACCOUNT_ID' => '9a4c2e17-3d58-4b60-a1f9-7c0e5d8b3a26']);

        self::assertStringContainsString('would place', $output);
    }

    /**
     * Runs an example with its client pointed at the mock: the SDK reads no base URL from the environment, so the harness adds it.
     *
     * @param array<string, string> $variables
     */
    private static function runExample(string $example, array $variables = []): string
    {
        $baseUrl = getenv('CONTRACT_BASE_URL');

        if ($baseUrl === false || $baseUrl === '') {
            self::markTestSkipped('CONTRACT_BASE_URL is not set: start `node contract/server.js` and set it to run the examples');
        }

        $variables += ['TRADERSPOST_TOKEN' => 'contract-test-token'];
        $before = [];

        foreach ($variables as $name => $value) {
            $before[$name] = getenv($name);
            putenv($name . '=' . $value);
        }

        $code = (string) file_get_contents(__DIR__ . '/../examples/' . $example);
        // an example that ends the process on a failure fails this test instead
        $code = str_replace(['<?php', "__DIR__ . '/../vendor/autoload.php'", 'new Client()', 'exit(1);'], ['', var_export(__DIR__ . '/../vendor/autoload.php', true), 'new Client(baseUrl: ' . var_export($baseUrl, true) . ')', "throw new \\RuntimeException('the example failed');"], $code);
        ob_start();

        try {
            eval($code);

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();

            foreach ($before as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function examples(): iterable
    {
        foreach (glob(__DIR__ . '/../examples/*.php') ?: [] as $file) {
            yield basename($file) => [$file];
        }
    }

    /** The first token provider of the README is the plain one: a refresh that succeeds, then one that gets no answer. */
    public function testTheTokenExampleStoresNoRefreshTokenWhileItIsSentNorAfterARefreshThatFails(): void
    {
        preg_match_all('/```php\n(.*?)```/s', (string) file_get_contents(__DIR__ . '/../README.md'), $blocks);
        $examples = array_values(array_filter($blocks[1], static fn (string $code): bool => str_contains($code, 'new Client(tokenProvider:')));
        self::assertNotEmpty($examples);
        $code = str_replace('$client = new Client(tokenProvider: ', '$provider = (', $examples[0]);

        foreach (['answered' => [null, 'rotated'], 'unanswered' => [null]] as $case => $expected) {
            $stored = [];
            $sentWhileStored = [];
            $http = new class ($case === 'answered', $stored, $sentWhileStored) implements \Psr\Http\Client\ClientInterface {
                /**
                 * @param list<?string>       $stored
                 * @param list<list<?string>> $sentWhileStored
                 */
                public function __construct(private bool $answers, private array &$stored, private array &$sentWhileStored)
                {
                }

                public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
                {
                    $this->sentWhileStored[] = $this->stored;

                    if (!$this->answers) {
                        throw new \GuzzleHttp\Exception\ConnectException('no answer', $request);
                    }

                    return new \GuzzleHttp\Psr7\Response(200, [], '{"access_token":"new","refresh_token":"rotated","expires_in":3600}');
                }
            };
            $oauth = new \TradersPost\OAuth\OAuth('https://api.example', 'app-1', httpClient: $http);
            $tokens = new \TradersPost\OAuth\TokenSet('old', refreshToken: 'r1', expiresAt: new \DateTimeImmutable('-1 hour'));
            $save = static function (\TradersPost\OAuth\TokenSet $set) use (&$stored): void {
                $stored[] = $set->refreshToken;
            };
            $provider = (static function () use ($code, $oauth, &$tokens, $save): \Closure {
                eval($code);

                return $provider;
            })();

            if ($case === 'answered') {
                self::assertSame('new', $provider());
            } else {
                foreach (['the refresh gets no answer', 'the token is not sent again'] as $call) {
                    try {
                        $provider();
                        self::fail($call);
                    } catch (\RuntimeException) {
                    }
                }
            }

            self::assertSame([[null]], $sentWhileStored, $case . ': one refresh, with no refresh token in the store');
            self::assertSame($expected, $stored, $case);
        }
    }

    /** The last token provider of the README is the one for fibers: it is run here with callers that overlap and give up. */
    public function testTheTokenExampleForFibersRefreshesOnceAndSurvivesACallerThatGivesUp(): void
    {
        preg_match_all('/```php\n(.*?)```/s', (string) file_get_contents(__DIR__ . '/../README.md'), $blocks);
        $examples = array_values(array_filter($blocks[1], static fn (string $code): bool => str_contains($code, 'new Client(tokenProvider:')));
        self::assertNotEmpty($examples);

        $refreshes = 0;
        $stored    = [];
        $sentWhileStored = [];
        $oauth     = new \TradersPost\OAuth\OAuth('https://api.example', 'app-1', httpClient: new class ($refreshes, $stored, $sentWhileStored) implements \Psr\Http\Client\ClientInterface {
            /**
             * @param list<?string>       $stored
             * @param list<list<?string>> $sentWhileStored
             */
            public function __construct(private int &$refreshes, private array &$stored, private array &$sentWhileStored)
            {
            }

            public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                ++$this->refreshes;
                $this->sentWhileStored[] = $this->stored;
                \Amp\delay(0.02); // as a client on the event loop, which the other fibers run beside

                return new \GuzzleHttp\Psr7\Response(200, [], '{"access_token":"new","refresh_token":"rotated","expires_in":3600}');
            }
        });
        $tokens = new \TradersPost\OAuth\TokenSet('old', refreshToken: 'r1', expiresAt: new \DateTimeImmutable('-1 hour'));
        $save   = static function (\TradersPost\OAuth\TokenSet $set) use (&$stored): void {
            $stored[] = $set->refreshToken;
        };
        $shutdown = array_values(array_filter($blocks[1], static fn (string $code): bool => str_contains($code, '$refreshing?->await()')));
        self::assertCount(1, $shutdown, 'the README says how to wait for the refresh before the program ends');
        $code = str_replace('$client = new Client(tokenProvider: ', '$provider = (', (string) end($examples));
        // the two blocks share their variables, as they do in a program
        [$provider, $end] = (static function () use ($code, $shutdown, $oauth, &$tokens, $save): array {
            eval($code);

            return [$provider, static function () use (&$refreshing, $shutdown): void {
                eval($shutdown[0]);
            }];
        })();

        $first  = \Amp\async($provider);
        $second = \Amp\async($provider);
        $third  = \Amp\async($provider);

        try {
            $first->await(new \Amp\TimeoutCancellation(0.001)); // the caller that started the refresh gives up
            self::fail('the caller should have given up');
        } catch (\Amp\CancelledException) {
        }

        $end(); // as a program that stops while the refresh runs
        self::assertSame([null, 'rotated'], $stored, 'the new tokens are stored before the program ends');
        self::assertSame(['new', 'new', 'new'], [$second->await(), $third->await(), $first->await()]);
        self::assertSame(1, $refreshes);
        self::assertSame([null, 'rotated'], $stored);
        self::assertSame([[null]], $sentWhileStored, 'the store holds no refresh token while it is sent');
    }

    /** An example that names a class or a constructor argument the package no longer has is a build failure, not a surprise for a reader. */
    #[DataProvider('examples')]
    public function testEveryExampleImportsClassesThatExistAndBuildsThemWithTheirOwnArguments(string $file): void
    {
        $source = (string) file_get_contents($file);
        $tokens = token_get_all($source, TOKEN_PARSE);

        preg_match_all('/^use ([A-Za-z\\\\]+);$/m', $source, $uses);
        self::assertNotSame([], $uses[1]);

        foreach ($uses[1] as $name) {
            self::assertTrue(class_exists($name) || interface_exists($name) || enum_exists($name), sprintf('%s: `use %s` names nothing', basename($file), $name));
        }

        foreach (self::constructions($tokens) as [$class, $names, $arrayStyle]) {
            $full = current(array_filter($uses[1], static fn (string $u): bool => str_ends_with($u, '\\' . $class)));

            if (!is_string($full) || !str_starts_with($full, 'TradersPost\\') || !class_exists($full)) {
                continue;
            }

            self::assertFalse($arrayStyle, $class . ' is built with named arguments');

            $parameters = array_map(static fn (\ReflectionParameter $p): string => $p->getName(), (new ReflectionClass($full))->getConstructor()?->getParameters() ?? []);

            foreach ($names as $name) {
                self::assertContains($name, $parameters, sprintf('%s: %s has no constructor argument `%s`', basename($file), $class, $name));
            }
        }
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
