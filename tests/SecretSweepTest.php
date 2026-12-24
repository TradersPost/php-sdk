<?php

declare(strict_types=1);

namespace TradersPost\Tests;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\Http\Client\ApplicationInterceptor;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request as AmpRequest;
use Amp\Http\Client\Response as AmpResponse;
use Closure;
use DeepCopy\DeepCopy;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionFunction;
use Throwable;
use TradersPost\Client;
use TradersPost\Model\WebhookUrl;
use TradersPost\OAuth\OAuth;
use TradersPost\OAuth\OAuthMetadata;
use TradersPost\OAuth\TokenSet;
use TradersPost\Streaming\SessionOpener;
use TradersPost\Streaming\StreamOptions;

use function Amp\async;

/**
 * Every secret the SDK handles is `HIDEME...` here. None may show in anything a dumper or an error reporter reads: the arguments of a
 * trace, a property (whatever `__debugInfo()` says, as an array cast and Symfony's `dump()` do) or a variable a closure captured.
 */
class SecretSweepTest extends TestCase
{
    private const URL = 'https://webhooks.example/trading/webhook/HIDEME-uuid/HIDEME-password';

    public function testNoObjectThatHoldsASecretShowsIt(): void
    {
        $oauth  = new OAuth('https://api.example', 'app-1', 'HIDEME-client', httpClient: new StubHttpClient(
            new Response(200, [], '{"access_token":"HIDEME-access","refresh_token":"HIDEME-refresh"}'),
            new Response(201, [], '{"client_id":"c","client_secret":"HIDEME-registered"}'),
        ));
        $tokens = $oauth->refresh('HIDEME-old');
        $app    = $oauth->register('app', ['https://app.example/cb']);
        $asked  = (new OAuth(clientId: 'app-1'))->newAuthorizationRequest('https://app.example/cb');
        $client = new Client('HIDEME-token', httpClient: new StubHttpClient(
            new Response(200, [], (string) json_encode(['url' => self::URL])),
            new Response(200, [], '{"ticket":"HIDEME-session","endpoints":{"market":{"url":"wss://s.example","ticket":"HIDEME-ticket"}}}'),
        ));
        $webhook = $client->strategies()->getWebhook('id');
        $session = $client->streaming()->open();

        // what is read still answers
        $this->assertSame('HIDEME-access', $tokens->accessToken);
        $this->assertSame('HIDEME-refresh', $tokens->refreshToken);
        $this->assertSame('HIDEME-registered', $app->clientSecret);
        $this->assertSame(43, strlen($asked->codeVerifier));
        $this->assertSame(self::URL, $webhook->getUrl());
        $this->assertSame(self::URL, $webhook['url']);
        $this->assertStringContainsString(self::URL, str_replace('\/', '/', (string) json_encode($webhook)));
        $this->assertSame('HIDEME-ticket', $session->getEndpoints()?->getMarket()?->getTicket());

        $verifier = $asked->codeVerifier;
        $helpers  = [$oauth, clone $oauth, $oauth->withMetadata(new OAuthMetadata('https://api.example', '', '', ''))];

        $helpers = [...$helpers, new OAuth('https://api.example', 'app-1', 'HIDEME-client')];

        foreach ([...$helpers, clone $tokens, $tokens, $app, new Client('HIDEME-token'), $webhook, $session] as $value) {
            $shown = self::shown($value);
            $at = strpos($shown, 'HIDEME');
            $this->assertFalse($at, $value::class . ': ' . ($at === false ? '' : str_replace("\0", ' ', substr($shown, max(0, $at - 600), 640))));
        }

        $this->assertStringNotContainsString($verifier, self::shown($asked));
    }

    public function testACloneAndTheAnnouncedEndpointsKeepTheSecret(): void
    {
        $http  = new StubHttpClient(...array_map(static fn () => new Response(200, [], '{"access_token":"a"}'), [1, 2]));
        $oauth = new OAuth('https://api.example', 'app-1', 'the-secret', httpClient: $http);

        (clone $oauth)->refresh('r');
        $oauth->withMetadata(new OAuthMetadata('https://api.example', '', '', ''))->refresh('r');

        foreach ($http->requests as $request) {
            $this->assertStringContainsString('client_secret=the-secret', (string) $request->getBody());
        }

        $this->assertCount(2, $http->requests);
    }

    public function testAHeldSecretStillComparesSerializesAndCopies(): void
    {
        $webhook = static fn (string $url): WebhookUrl => new WebhookUrl(webhookId: 'w', url: $url);

        $this->assertTrue($webhook('https://a') == $webhook('https://a'));
        $this->assertFalse($webhook('https://a') == $webhook('https://b'), 'a rotated address is another one');
        $this->assertFalse(new TokenSet('a', refreshToken: 'r1') == new TokenSet('a', refreshToken: 'r2'));
        $this->assertTrue(new TokenSet('a') == new TokenSet('a'));

        foreach ([unserialize(serialize($webhook(self::URL))), (new DeepCopy())->copy($webhook(self::URL))] as $copy) {
            $this->assertInstanceOf(WebhookUrl::class, $copy);
            $this->assertSame(self::URL, $copy->getUrl());
        }

        $this->assertStringNotContainsString('HIDEME', self::shown(unserialize(serialize($webhook(self::URL)))));
    }

    public function testNoErrorShowsASecretInItsChainOrTrace(): void
    {
        if (PHP_VERSION_ID < 80200) {
            $this->markTestSkipped('PHP 8.1 has no #[\SensitiveParameter].');
        }

        $calls = [];

        foreach ([
            'cut off' => '{"url": "' . self::URL,
            'wrong shape' => '{"url":{"a":"HIDEME-url"},"result":{"url":{"a":"HIDEME-url"}},"subprotocol":{"a":"HIDEME-ticket"}}',
            'not an object' => '"HIDEME-text"',
        ] as $case => $body) {
            $client = static fn (): Client => new Client('HIDEME-token', httpClient: new StubHttpClient(new Response(200, [], $body)));
            $calls['rotate, ' . $case]  = static fn () => $client()->strategies()->rotateWebhook('id');
            $calls['webhook, ' . $case] = static fn () => $client()->strategies()->getWebhook('id');
            $calls['session, ' . $case] = static fn () => $client()->streaming()->open();
        }

        foreach ([
            'refused' => new Response(400, [], '{"error":"invalid_grant"}'),
            'cut off' => new Response(200, [], '{"access_token":"HIDEME-access'),
            'no access token' => new Response(200, [], '{"refresh_token":"HIDEME-refresh"}'),
            'not bearer' => new Response(200, [], '{"access_token":"HIDEME-access","token_type":"mac","refresh_token":"HIDEME-refresh"}'),
            'too large' => new Response(200, [], str_repeat('HIDEME', 200000)),
            'down' => new ConnectException('refused', new Request('GET', 'https://api.example')),
        ] as $case => $answer) {
            $oauth = static fn (): OAuth => new OAuth('https://api.example', 'app-1', 'HIDEME-client', httpClient: new StubHttpClient($answer));
            $basic = static fn (): OAuth => new OAuth('https://api.example', 'app-1', 'HIDEME-client', \TradersPost\OAuth\ClientAuthMethod::CLIENT_SECRET_BASIC, new StubHttpClient($answer));
            $calls['exchange, ' . $case] = static fn () => $oauth()->exchange('HIDEME-code', 'https://app.example/cb', str_repeat('HIDEMEverifier', 4));
            $calls['refresh, ' . $case]  = static fn () => $basic()->refresh('HIDEME-refresh');
            $calls['register, ' . $case] = static fn () => $oauth()->register('app', ['https://app.example/cb']);
        }

        $calls['a gateway with a password'] = static fn () => new StreamOptions(gatewayUrl: 'wss://user:HIDEME-password@s.example');
        $calls['a base URL with a password'] = static fn () => new Client('HIDEME-token', baseUrl: 'https://user:HIDEME-password@api.example');
        $calls['a redirect of another sign-in'] = static fn () => OAuth::parseCallback('https://app.example/cb?code=HIDEME-code&state=other', 'HIDEME-state', 'https://api.example');
        $calls['no session answer'] = static fn () => (new SessionOpener((new Client('HIDEME-token', baseUrl: 'http://127.0.0.1:1'))->streamingSession()))->open();
        $calls['no answer'] = static fn () => (new Client('HIDEME-token', baseUrl: 'http://127.0.0.1:1'))->strategies()->rotateWebhook('id');

        $failed = 0;

        foreach ($calls as $name => $call) {
            try {
                $call();
            } catch (Throwable $e) {
                ++$failed;

                for ($error = $e; $error !== null; $error = $error->getPrevious()) {
                    $shown = (string) $error . self::shown($error->getTrace()) . self::shown($error);
                    $at    = strpos($shown, 'HIDEME');
                    $this->assertFalse($at, $name . ', ' . $error::class . ': ' . ($at === false ? '' : substr($shown, max(0, $at - 150), 200)));
                }
            }
        }

        $this->assertGreaterThan(20, $failed);
    }

    /**
     * What a client of the caller, a token provider or a cancellation raises, from inside the client where the frames hold the request,
     * outside a fiber and in one that was resumed with the secret.
     *
     * @return iterable<string, array{Closure(Closure(RequestInterface): never): mixed, class-string<Throwable>}>
     */
    public static function failuresInsideTheClient(): iterable
    {
        $raised = [
            'cancelled'                     => static fn (): Throwable => new CancelledException(),
            'a runtime error'               => static fn (): Throwable => new \RuntimeException('gave up'),
            'a client error with a cause'   => static fn (): Throwable => new ConnectException('refused', new Request('GET', 'https://api.example'), new \RuntimeException('cause')),
        ];
        $calls = [
            'a write'          => static fn (ClientInterface $http) => (new Client('HIDEME-token', httpClient: $http))->orders()->cancel('account', 'order'),
            'a read'           => static fn (ClientInterface $http) => (new Client('HIDEME-token', httpClient: $http))->account()->get(),
            'a refresh'        => static fn (ClientInterface $http) => (new OAuth('https://api.example', 'app-1', 'HIDEME-client', httpClient: $http))->refresh('HIDEME-refresh'),
            'an exchange'      => static fn (ClientInterface $http) => (new OAuth('https://api.example', 'app-1', 'HIDEME-client', httpClient: $http))->exchange('HIDEME-code', 'https://app.example/cb', str_repeat('HIDEMEverifier', 4)),
        ];

        foreach ($calls as $call => $make) {
            foreach ($raised as $kind => $failure) {
                yield $call . ', ' . $kind => [$make, $failure];
            }
        }
    }

    /**
     * @param Closure(ClientInterface): mixed $make
     * @param Closure(): Throwable            $failure
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failuresInsideTheClient')]
    public function testNoFailureInsideAClientShowsASecret(Closure $make, Closure $failure): void
    {
        if (PHP_VERSION_ID < 80200) {
            $this->markTestSkipped('PHP 8.1 has no #[\SensitiveParameter].');
        }

        foreach ([false, true] as $inAFiber) {
            $http = new class ($failure, $inAFiber) implements ClientInterface {
                public function __construct(private readonly Closure $failure, private readonly bool $inAFiber)
                {
                }

                public function sendRequest(RequestInterface $request): ResponseInterface
                {
                    if ($this->inAFiber) {
                        // the fiber is resumed with the request, which every trace made from now on records
                        async(static fn (): RequestInterface => $request)->await();
                    }

                    throw ($this->failure)();
                }
            };
            $call = static fn () => $make($http);

            try {
                $inAFiber ? async($call)->await() : $call();
                $this->fail('should fail');
            } catch (Throwable $e) {
                $this->assertNoSecretInTheChain($e, $inAFiber ? 'in a fiber' : 'outside');
            }
        }
    }

    /** What the caller's own code raises comes back as it was, the same object with the same words, without the arguments of its frames. */
    public function testWhatTheCallersCodeRaisesKeepsItsFormAndLosesItsArguments(): void
    {
        if (PHP_VERSION_ID < 80200) {
            $this->markTestSkipped('PHP 8.1 has no #[\SensitiveParameter].');
        }

        $mine    = null;
        $failing = static function (RequestInterface|ResponseInterface $message, ?RequestInterface $request = null) use (&$mine): never {
            $mine = new \RuntimeException('mine', 0, new \LogicException('behind mine'));

            throw $mine;
        };
        $reading = new class ($failing) implements ClientInterface {
            public function __construct(private readonly Closure $fail)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                ($this->fail)($request);
            }
        };
        $calls = [
            'a read the client fails'  => static fn () => (new Client('HIDEME-token', httpClient: $reading))->account()->get(),
            'a read the hook fails'    => static fn () => (new Client('HIDEME-token', httpClient: new StubHttpClient(new Response(200, [], '{}')), onResponse: $failing))->account()->get(),
            'a write the hook fails'   => static fn () => (new Client('HIDEME-token', httpClient: new StubHttpClient(new Response(200, [], '{}')), onResponse: $failing))->orders()->cancel('account', 'order'),
            'a secret the hook fails'  => static fn () => (new Client('HIDEME-token', httpClient: new StubHttpClient(new Response(200, [], '{}')), onResponse: $failing))->strategies()->rotateWebhook('id'),
        ];

        foreach ($calls as $name => $call) {
            try {
                $call();
                $this->fail($name . ': should fail');
            } catch (Throwable $e) {
                $this->assertNoSecretInTheChain($e, $name);

                if (str_starts_with($name, 'a read')) {
                    $this->assertSame($mine, $e, $name);
                    $this->assertSame('mine', $e->getMessage());
                } elseif ($name === 'a write the hook fails') {
                    $this->assertSame($mine, $e->getPrevious(), $name);
                }
            }
        }
    }

    public function testNoFailureInsideAClientOfTheStreamSessionShowsTheToken(): void
    {
        if (PHP_VERSION_ID < 80200) {
            $this->markTestSkipped('PHP 8.1 has no #[\SensitiveParameter].');
        }

        foreach ([new CancelledException(), new \RuntimeException('gave up')] as $failure) {
            $interceptor = new class ($failure::class) implements ApplicationInterceptor {
                public function __construct(private readonly string $class)
                {
                }

                public function request(AmpRequest $request, Cancellation $cancellation, DelegateHttpClient $httpClient): AmpResponse
                {
                    throw new $this->class();
                }
            };
            $opener = new SessionOpener((new Client('HIDEME-token'))->streamingSession(), (new HttpClientBuilder())->intercept($interceptor)->build());

            try {
                $opener->open();
                $this->fail('should fail');
            } catch (Throwable $e) {
                $this->assertNoSecretInTheChain($e, $failure::class);
            }
        }
    }

    public function testTheCauseOfATokenProviderExceptionKeepsNoValueItsFiberWasResumedWith(): void
    {
        if (PHP_VERSION_ID < 80200) {
            $this->markTestSkipped('PHP 8.1 has no #[\SensitiveParameter].');
        }

        foreach ([\RuntimeException::class, \Error::class] as $class) {
            $provider = static function () use ($class): string {
                $token = async(static fn (): string => 'HIDEME-token')->await();

                throw new $class('no token for ' . strlen($token) . ' characters');
            };
            $client = new Client(tokenProvider: $provider, httpClient: new StubHttpClient());

            try {
                async(static fn () => $client->account()->get())->await();
                $this->fail('should fail');
            } catch (Throwable $e) {
                $this->assertInstanceOf($class, $e->getPrevious());
                $this->assertNoSecretInTheChain($e, $class);
            }
        }
    }

    public function testAChainThatLoopsIsCleanedOnce(): void
    {
        $first  = new \RuntimeException('first');
        $second = new \RuntimeException('second', 0, $first);
        (new \ReflectionProperty(\Exception::class, 'previous'))->setValue($first, $second);

        \TradersPost\Internal\Traces::withoutResumedValues($second);

        $this->assertSame($first, $second->getPrevious());
    }

    private function assertNoSecretInTheChain(Throwable $e, string $case): void
    {
        for ($error = $e; $error !== null; $error = $error->getPrevious()) {
            $shown = (string) $error . self::shown($error->getTrace()) . self::shown($error);
            $at    = strpos($shown, 'HIDEME');
            $this->assertFalse($at, $case . ', ' . $error::class . ': ' . ($at === false ? '' : str_replace("\0", ' ', substr($shown, max(0, $at - 300), 340))));
        }
    }

    /** A parameter named like a secret says so, so a trace leaves it out: the next one is not forgotten. */
    public function testEveryParameterThatCanHoldASecretIsSensitive(): void
    {
        // a name that looks like a secret on a parameter that holds none
        $plain = [
            'OAuth\OAuth::protectedResourceAt:metadataUrl', 'OAuth\OAuth::getJson:url', 'OAuth\OAuth::uri:url', 'OAuth\OAuth::printable:url',
            'OAuth\OAuth::request:url', 'OAuth\ClientMetadataDocument::__construct:logoUri', 'OAuth\OAuthException::__construct:errorCode',
        ];
        $secret = '/token$|ticket|secret|verifier|^state$|^code$|body|answer$|headers$|url$|request$|^sent$|^text$|^form$|^data$|^string$|^raw$/i';
        $bare   = [];
        $root   = dirname(__DIR__) . '/src';

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $name  = str_replace('/', '\\', substr($file->getPathname(), strlen($root) + 1, -4));
            $class = 'TradersPost\\' . $name;

            // the resources take ids and models, and a stream message holds no secret of the SDK
            if (str_starts_with($name, 'Resource') || str_starts_with($name, 'Streaming\Message') || ! class_exists($class)) {
                continue;
            }

            foreach ((new ReflectionClass($class))->getMethods() as $method) {
                if ($method->getFileName() !== $file->getPathname()) {
                    continue;
                }

                foreach ($method->getParameters() as $parameter) {
                    $at = $name . '::' . $method->getName() . ':' . $parameter->getName();

                    if (preg_match($secret, $parameter->getName()) === 1 && preg_match('/bool|int|float/', (string) $parameter->getType()) !== 1
                        && $parameter->getAttributes(\SensitiveParameter::class) === [] && ! in_array($at, $plain, true)) {
                        $bare[] = $at;
                    }
                }
            }
        }

        $this->assertSame([], $bare);
    }

    /**
     * A trace holds the arguments of its frames: a parameter that can carry an answer, a request or what a callback or a client threw
     * says so too.
     */
    public function testEveryParameterThatCanCarryARequestOrAnExceptionIsSensitive(): void
    {
        $carries = [\Throwable::class, \Psr\Http\Message\MessageInterface::class, \Amp\Http\HttpMessage::class];
        $bare    = [];
        $root    = dirname(__DIR__) . '/src';

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            $name  = str_replace('/', '\\', substr($file->getPathname(), strlen($root) + 1, -4));
            $class = 'TradersPost\\' . $name;

            if ($file->getExtension() !== 'php' || str_starts_with($name, 'Resource') || ! class_exists($class)) {
                continue;
            }

            foreach ((new ReflectionClass($class))->getMethods() as $method) {
                // an exception's trace is taken before its constructor runs
                if ($method->getFileName() !== $file->getPathname() || ($method->isConstructor() && is_a($class, \Throwable::class, true))) {
                    continue;
                }

                foreach ($method->getParameters() as $parameter) {
                    $types = $parameter->getType() instanceof \ReflectionUnionType ? $parameter->getType()->getTypes() : [$parameter->getType()];

                    foreach ($types as $type) {
                        $named = $type instanceof \ReflectionNamedType ? $type->getName() : '';

                        if (array_filter($carries, static fn (string $carrier): bool => is_a($named, $carrier, true)) !== [] && $parameter->getAttributes(\SensitiveParameter::class) === []) {
                            $bare[] = $name . '::' . $method->getName() . ':' . $parameter->getName();
                        }
                    }
                }
            }
        }

        $this->assertSame([], $bare);
    }

    /** Everything `print_r`, `var_dump`, `var_export`, an array cast and a dumper that reads properties and captured variables show. */
    private static function shown(mixed $value): string
    {
        $out  = '';
        $seen = [];
        self::walk($value, $seen, $out, 0);

        if (is_object($value) && ! $value instanceof Throwable) {
            ob_start();
            var_dump($value);
            $out .= print_r($value, true) . ob_get_clean() . @var_export($value, true) . print_r((array) $value, true);
        }

        return $out;
    }

    /**
     * The strings a few levels deep, by the real properties. The event loop, the test's own doubles and the reporter's own are left out.
     *
     * @param array<int, true> $seen
     */
    private static function walk(mixed $value, array &$seen, string &$out, int $depth): void
    {
        if (is_string($value)) {
            $out .= $value . "\n";
        }

        if ($depth > 7 || (! is_array($value) && ! is_object($value))) {
            return;
        }

        if (is_object($value)) {
            if (isset($seen[spl_object_id($value)]) || preg_match('/^(Revolt\\\\|TradersPost\\\\Tests\\\\|PHPUnit\\\\)/', $value::class) === 1) {
                return;
            }

            $seen[spl_object_id($value)] = true;

            if ($value instanceof Closure) {
                $closure = new ReflectionFunction($value);

                // a test's own closures hold the test's values
                if (str_starts_with((string) $closure->getFileName(), __DIR__)) {
                    return;
                }

                $value = [$closure->getStaticVariables(), $closure->getClosureThis()];
            } else {
                $value = (array) $value;
            }
        }

        foreach ($value as $key => $item) {
            $out .= $key . "\n";
            self::walk($item, $seen, $out, $depth + 1);
        }
    }
}
