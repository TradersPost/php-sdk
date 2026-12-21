# TradersPost PHP SDK

The PHP client for the [TradersPost API](https://docs.traderspost.io). Use it to
read and change your account, strategies, subscriptions, orders and positions from PHP code.

| | |
|---|---|
| Package | `traderspost/sdk` (Packagist) |
| Requires | PHP 8.1 or newer, any PSR-18 HTTP client (Guzzle is the default) |
| API | `https://api.traderspost.io`, version 1 (`/v1`) |
| Status | **Preview.** Not published to Packagist yet. |

## Install

Until the package is on Packagist, point Composer at the repository in your `composer.json`, then require it:

```json
{
    "repositories": [{ "type": "vcs", "url": "https://github.com/TradersPost/traderspost-php" }]
}
```

```bash
composer require traderspost/sdk:dev-main
```

Once published: `composer require traderspost/sdk`.

## Authentication

Every call sends `Authorization: Bearer <token>`. A token is one of:

- a **personal API token**, made in your account settings, for your own account;
- an **OAuth access token**, which a trader's approval gives your app, for the accounts that approved it.

A token acts for one account and carries the scopes it was given. Live trading needs `write:trading:live`; the default scopes
cover reading, configuration and paper trading. Keep tokens out of source control: read them from the environment.
`new Client()` reads the environment variable `TRADERSPOST_TOKEN`, and calls the production API unless you pass `baseUrl:` (the SDK reads no other environment variable, so a stray `TRADERSPOST_BASE_URL` cannot redirect your token): **pass it before you run the quick start against a development or staging host**, or the token goes to production; without a token (passed or in the environment) it throws a
`ConfigurationException` at once, and never sends an empty bearer.

## Quick start

```php
<?php

require __DIR__ . '/../vendor/autoload.php';

use TradersPost\Client;

// The token comes from the environment variable TRADERSPOST_TOKEN. The API is https://api.traderspost.io.
$client = new Client();

$strategies = $client->strategies()->list(owned: true);

foreach ($strategies->getData() ?? [] as $strategy) {
    echo $strategy->getId(), ' ', $strategy->getName(), "\n";
}
```

[`examples/quickstart.php`](examples/quickstart.php) is this snippet, and CI compiles it.

## The client

`new TradersPost\Client()` is the entry point. It has one method per group of the API (`account()`, `strategies()`, `orders()`,
`connectionAccounts()`, ...) with one method per operation, named for what it does. Parameters are camelCase and are named
arguments, so `list(owned: true)` is part of the API.

```php
$account = $client->account()->get();
$order = $client->orders()->create($connectionAccountId, new CreateOrderInput(
    symbol: 'AAPL',
    side: OrderSide::BUY,
    orderType: OrderType::MARKET,
    quantity: '10',
));
$enabled = $client->strategies()->enable('strategy-id');
```

Requests and responses are the models of `TradersPost\Model` (`StrategyList`, ...). A model is built with named arguments (a field left out is not sent) and every getter returns `null` for a field that is not there. Decimal amounts such as `quantity` and
prices are **strings**, so nothing is rounded on the way. `TradersPost\Client` and the resources (`TradersPost\Resource\StrategiesResource`,
...) are plain, non-final classes that implement `TradersPost\ClientInterface` and `TradersPost\Resource\StrategiesResourceInterface`, ...
Everything under `TradersPost\Api`, `TradersPost\Internal`, `TradersPost\Configuration`, `TradersPost\ObjectSerializer` and
`TradersPost\ApiException` is generated or internal plumbing: do not depend on it.

## Configuration

```php
$client = new Client(
    token: 'your-token',                       // default: the environment variable TRADERSPOST_TOKEN
    baseUrl: 'https://api.traderspost.io',     // default: this; never read from the environment
    timeout: 30.0,                             // seconds per request, default 30
    httpClient: $psr18Client,                  // default: a Guzzle client
    userAgentSuffix: 'my-app/1.4',             // appended to the User-Agent
    onResponse: fn ($response, $request) => null,           // sees every answer
    gatewayUrl: null,                          // the streaming gateway, when it is not where the session says
);
```

- `httpClient` is any [PSR-18](https://www.php-fig.org/psr/psr-18/) client: your Guzzle client (with its proxy, TLS or middleware
  settings), Symfony's `Psr18Client`, or a test double. It keeps its own timeouts: `timeout` applies only to the default client.
  The package still installs Guzzle, because it is the default client and the generated code builds on its interfaces.
- `onResponse` is called with every answer received, a success or not, and the request: read `X-Request-Id`, `RateLimit-*` or
  `Idempotent-Replayed` of a call that succeeded (`fn ($response) => $log->info($response->getHeaderLine('Idempotent-Replayed'))`).
- `TradersPost\Client::VERSION` is the version of the SDK, as the User-Agent says.
- Parameters that take a comma separated list (`symbols`, `assetClasses`) also take an array: `symbols: ['AAPL', 'MSFT']`. The
  `start` and `end` of a `dateRange: DateRange::CUSTOM` take a `DateTimeInterface` (sent as RFC 3339) or an RFC 3339 string. The
  `id` of an object that another one hangs on is named for it (`orders()->list($connectionAccountId)`). A body you leave out is sent as `{}`.
- A client holds no state that a call changes, so create one and reuse it for every call of the process. PHP closes the connections
  when the client is destroyed; there is nothing to `close()`.

### Options of one call

The last argument of every operation, `options: new RequestOptions(...)`, sets what one call needs and nothing else:

```php
use TradersPost\RequestOptions;

$orders = $client->orders()->list(
    $connectionAccountId,
    options: new RequestOptions(
        timeout: 5.0,                            // seconds for this call, instead of the client's
        headers: ['X-Trace-Id' => 'abc-123'],    // extra headers; never Authorization, Content-Type, Accept or Idempotency-Key
        onResponse: fn ($response, $request) => null,   // sees the answer of this call, after the client's own onResponse
    ),
);

$client->strategies()->enable($id, options: new RequestOptions(idempotencyKey: 'my-key'));
```

`idempotencyKey` is for writes (a read refuses it with an `InvalidArgumentException`). `listAll()` passes the options to every page. The
`timeout` is enforced when the client sends through Guzzle (the default, or a Guzzle client you give); another PSR-18 client keeps its own
timeouts. PHP has no standard cancellation handle, so there is none: stop a call with its `timeout`, and the SDK never retries.

### Ids, enums and decimals

- Ids are strings, as the API sends them: pass what a model's `getId()` returned straight back (`$client->orders()->get($accountId, $order->getId())`).
  The getters of a model are nullable, so a strict static analyser asks you to check for `null` first.
- An enum value this version of the SDK does not know does not fail the call: the getter answers the enum's `UNRECOGNIZED`
  case, `$model->hasUnknownValue('asset_class')` is true and `$model->rawValue('asset_class')` is the string the server sent, which is also
  what is sent back if you send the model again.
- Decimals (prices, quantities) are strings with the exact digits (`'0.30000000000000004'`). A float or an integer is not accepted
  (a `TypeError`), and so is anything but a plain decimal such as `1e3` or `1,5`, so no digit is lost on the way.
- Types named `...Written`, `...Previewed` and `...Outcome` are the wrappers of a dry run: the client returns the result or the preview
  itself, so you never name them. They are marked `@internal`; PHP cannot enforce that (a static analyser or your IDE does), so do not type against them.

## Another environment (development and testing)

Without any configuration the client talks to production. To point it at another environment (a development or staging stack) use one of
three explicit ways; the plain constructor never reads the URL variables, so a stray variable cannot send your token to another server.

```php
use TradersPost\Client;
use TradersPost\Streaming\StreamOptions;

// 1. Options
$client = new Client(token: 'dev-token', baseUrl: 'https://api.dev.example.test', gatewayUrl: 'wss://stream.dev.example.test');

// 2. The opt-in helper: reads TRADERSPOST_TOKEN, TRADERSPOST_BASE_URL and TRADERSPOST_GATEWAY_URL, and nothing else.
//    An argument you pass wins over its variable; an empty variable counts as unset.
$client = Client::fromEnv();

// 3. For one stream only, the gateway option (it wins over the client's gatewayUrl)
$options = new StreamOptions(gatewayUrl: 'wss://stream.dev.example.test');
```

`Client::fromEnv()` is for development, tests and the CI of your own application: a customer-facing application uses the plain constructor.
A stack with its own certificate authority needs that CA trusted by the HTTP clients: see [Gateway host, private CA and amphp](#gateway-host-private-ca-and-amphp).
Both the REST calls (Guzzle `verify`) and the stream (session call and WebSocket socket, one amphp `HttpClient`) are tested against local TLS servers signed by a throwaway CA.

## Pagination

A list method answers one page. Its `listAll` twin (`$client->strategies()->listAll(...)`, `$client->subscriptions()->listAll(...)`, ...) takes the same filters and returns a `Generator` over the items of every page: it follows `next_cursor` for you and fetches the next page only when the loop needs it. `limit` sets the size of a page.

```php
foreach ($client->strategies()->listAll(owned: true, limit: 100) as $strategy) {
    echo $strategy->getName(), "\n";
}
```

To walk the pages yourself, pass `cursor:` to `list()` with the `next_cursor` of the page before.

## Dry runs

An operation that can be previewed is two methods. `enable()` does it and answers the result; `previewEnable()` changes nothing and
answers what would happen.

```php
$preview = $client->strategies()->previewEnable('strategy-id');

foreach ($preview->getWouldChange() ?? [] as $strategy) {
    echo 'would enable ', $strategy->getName(), "\n";
}

$result = $client->strategies()->enable('strategy-id');
echo $result->getChanged() ? "enabled\n" : "was enabled already\n";
```

## Errors

Every failed call throws a subclass of `TradersPost\Exception\TradersPostException`; catch that one to catch them all.

| Exception | When |
|---|---|
| `TradersPostException` | the root: catch it to catch every failure |
| `ApiErrorException` | the API answered with an error: any status not listed below is this class itself; `$status`, `$problemCode`, `$problem`, `$requestId`, `$retryAfter`, `$headers`, `$body` |
| `BadRequestException` | 400, for example an invalid cursor; read `$problemCode` |
| `ValidationException` | 422 (a kind of `BadRequestException`): `errors()` lists each refused field and why (empty for a business refusal such as `order_refused`: see `$problemCode`) |
| `AuthenticationException` | 401: the token is missing, wrong, expired or revoked |
| `PaymentRequiredException` | 402: the plan does not include the API |
| `PermissionException` | 403: a scope or the account; `requiredScopes()` |
| `NotFoundException` | 404 |
| `ConflictException` | 409 |
| `RateLimitException` | 429: `$retryAfter` seconds |
| `ServerException` | 5xx |
| `ConnectionException` | no answer: unreachable or a broken connection |
| `TimeoutException` | no answer in time (a kind of failure with no HTTP status) |
| `ConfigurationException` | the client was built without a token, or with an option out of range |
| `InvalidArgumentException` | the client refused to send an argument that is out of range or incomplete: nothing was sent |

`ConnectionException`, `TimeoutException`, `ConfigurationException` and `InvalidArgumentException` are not `ApiErrorException`s: they have no status.

Every exception has `isRetryable()` and `$outcomeUnknown`, and they are never both true. `$outcomeUnknown` is true only for a write (POST, PUT, PATCH, DELETE), and only when it may have been applied. The exact rule:

1. The request was sent and no answer came: a `TimeoutException` or `ConnectionException` after the request left (a connection that was refused, an unresolved host or a failed TLS handshake means it never left: not unknown).
2. The API answered 408, 502 or 504.
3. The API answered 503 without a `Retry-After` header, or with one and also the `outcome_unknown` flag in the problem body or `Idempotency-Key-Kept: true`.
4. The API answered any other 5xx and says `outcome_unknown` (problem body) or `Idempotency-Key-Kept: true`.
5. The call is an order or position write (placing, changing or cancelling an order, cancelling all orders, closing a position or all positions) and the answer is any 5xx or 408, whatever `Retry-After` or the body says. This is the one rule of every TradersPost SDK: a failure on our side cannot tell whether the request had already reached the broker, and a duplicate order costs money while a missed one only costs a look, so the SDK never advises repeating it (`isRetryable()` is false).

A read is never outcome-unknown. 429 is never outcome-unknown (nothing was applied). When `$outcomeUnknown` is true, read the state first, or repeat the write with the same `$idempotencyKey`, which is safe whatever happened. `isRetryable()` is true for a read that failed in transit or with 502, 503 or 504, a 429, a write that was never sent, and a 503 with `Retry-After`; it is a hint only: the SDK never retries.

An `ApiErrorException` carries `$status` (the HTTP status; `getCode()` too), `$problemCode` (the API's stable code: `not_found`, `validation_failed`,
`rate_limited`, ...), `getMessage()` (the problem's `detail`, nothing else of the answer), `$problem` (the parsed
`application/problem+json`, a `TradersPost\Model\Problem`), `$requestId` (quote it to support), `$retryAfter` (float seconds, from delta-seconds or an HTTP date; null when absent), `$headers` (all of them), `$body` (the raw body), `$idempotencyKey` (the key sent with a write; null for a read), `getPrevious()` (the cause of a `ConnectionException` or `TimeoutException`), and
`isRetryable()` and `isKeyKept()`. `isRetryable()` is only a hint: true where sending the same call again is safe (with the same key for a write), false for a write that may have been applied. The SDK never retries. `isKeyKept()` says the API kept the `Idempotency-Key` of the failed call: send the call again with a new key.

```php
use TradersPost\Exception\NotFoundException;
use TradersPost\Exception\RateLimitException;
use TradersPost\Exception\TradersPostException;
use TradersPost\Exception\ValidationException;
use TradersPost\Model\FieldError;

try {
    $client->orders()->create($connectionAccountId, $input);
} catch (ValidationException $e) {
    foreach ($e->errors() as $error) {
        if ($error instanceof FieldError) {
            echo $error->getField(), ': ', $error->getMessage(), "\n";
        }
    }
} catch (NotFoundException) {
    echo "no such connection account\n";
} catch (RateLimitException $e) {
    echo 'limited, the API asks for ', $e->retryAfter, " s\n";
} catch (TradersPostException $e) {
    error_log($e->problemCode . ' ' . $e->requestId . ' ' . $e->getMessage());
}
```

## Failures and idempotency

The SDK never retries a call: handle a failure yourself. Every exception carries what you need to decide (`$status`, `$headers`, `$body`, `$requestId`, `$retryAfter`, `$idempotencyKey`), and `isRetryable()` is a hint of whether sending the same call again is safe.

Every write (POST, PUT, PATCH, DELETE) is sent with an `Idempotency-Key` header: a random UUID for the call, or the key you pass
(`enable($id, idempotencyKey: 'my-key')`). The exception of a failed write carries the key that was sent: repeat the write with it and the API
applies it at most once.

```php
use TradersPost\Exception\RateLimitException;

try {
    $client->strategies()->enable($id);
} catch (RateLimitException $e) {
    sleep((int) ceil($e->retryAfter ?? 1.0));                               // the wait is yours: the API asked for $e->retryAfter seconds
    $client->strategies()->enable($id, idempotencyKey: $e->idempotencyKey); // the same key: the write is applied at most once
}
```

Whether to repeat is yours to judge. A missed order is better than a duplicate one: after a 502, a 503 without `Retry-After`, a 504, a timeout or a
lost connection a write may have been applied, so read the state first (`isRetryable()` is false), or repeat it with the same key, which is safe
whatever happened.

## Testing your code

Type against `TradersPost\ClientInterface` and the resource interfaces and mock them, or give the real client a test double of the
network. Neither needs a server.

```php
use PHPUnit\Framework\TestCase;
use TradersPost\ClientInterface;
use TradersPost\Exception\NotFoundException;
use TradersPost\Resource\StrategiesResourceInterface;

/** Your code: it takes the interface, so a test passes a mock. */
final class StrategyNames
{
    public function __construct(private readonly ClientInterface $client)
    {
    }

    public function of(string $id): ?string
    {
        try {
            return $this->client->strategies()->get($id)->getName();
        } catch (NotFoundException) {
            return null;
        }
    }
}

final class StrategyNamesTest extends TestCase
{
    public function testAMissingStrategyHasNoName(): void
    {
        $strategies = $this->createMock(StrategiesResourceInterface::class);
        $strategies->method('get')->willThrowException(new NotFoundException('No such strategy.', 404, 'not_found'));
        $client = $this->createMock(ClientInterface::class);
        $client->method('strategies')->willReturn($strategies);

        $this->assertNull((new StrategyNames($client))->of('missing'));
    }
}
```

Models are built with named arguments, so a typo is an error: `new Strategy(id: 's-1', name: 'Momentum')`. A field you leave out reads
as `null`, so a fake needs only the fields your code reads.

To test the SDK's own behavior (errors, `retryAfter`) with your code, inject a PSR-18 client that answers what you script:
`new Client('test-token', httpClient: $stub)`; the SDK's [`tests/StubHttpClient.php`](tests/StubHttpClient.php) is a short example.

## Streaming

Real-time quotes, orders and positions arrive over WebSockets, as typed messages in a plain `foreach`. The WebSocket package is optional,
so a project that only calls the REST API does not install it:

```bash
composer require amphp/websocket-client
```

```php
<?php

use Amp\DeferredCancellation;
use Revolt\EventLoop;
use TradersPost\Client;
use TradersPost\Streaming\Message\OrderEvent;
use TradersPost\Streaming\Message\Quote;
use TradersPost\Streaming\Message\Reconnected;
use TradersPost\Streaming\Message\Reconnecting;
use TradersPost\Streaming\Message\Snapshot;
use TradersPost\Streaming\Stream;
use TradersPost\Streaming\StreamException;
use TradersPost\Streaming\Subscription;

// The token comes from the environment variable TRADERSPOST_TOKEN, like every call of the client.
$client = new Client();

// One socket for quotes and one for orders and positions; each is opened only if you subscribe to something it carries.
$stream = Stream::open($client, [
    Subscription::quotes(['AAPL', 'MSFT'], minIntervalMs: 250),
    Subscription::trade(),
]);

// Ctrl+C ends the loop cleanly and closes both sockets.
$cancel = new DeferredCancellation();
EventLoop::onSignal(SIGINT, static fn () => $cancel->cancel());

try {
    foreach ($stream->messages($cancel->getCancellation()) as $message) {
        match (true) {
            $message instanceof Quote => printf("%s bid %s ask %s\n", $message->symbol(), $message->bid(), $message->ask()),
            $message instanceof OrderEvent => printf("order %s: %s\n", $message->orderId() ?? '?', $message->event()),
            $message instanceof Snapshot => printf("snapshot of %s: %d items\n", $message->stream(), count($message->items())),
            // The connection was replaced: what you hold may be stale until the snapshots that follow arrive.
            $message instanceof Reconnected => printf("%s reconnected\n", $message->endpoint->value),
            // Not connected: the session could not be opened (a 503, say) or the socket ended. The next try is in delay() seconds.
            $message instanceof Reconnecting => printf("%s: %s, attempt %d in %.1f s\n", $message->endpoint->value, $message->reason(), $message->attempt(), $message->delay()),
            default => null,
        };
    }
} catch (StreamException $e) {
    // An endpoint cannot be reconnected (access removed, replaced by a newer connection ...): $e->reason says why.
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
```

A `Stream` runs on the [Revolt](https://revolt.run) event loop (amphp), so it is for scripts and workers run from the command line, not
for PHP-FPM or other request-per-process runtimes. Without the package, `Stream::open()` throws a `StreamingDependencyException` that
says `composer require amphp/websocket-client`.

- Quotes use the market endpoint and orders and positions the trading endpoint: a stream opens only the sockets its subscriptions need.
  `Subscription::quotes()`, `orders()`, `positions()` and `trade()` (both) take the accounts, symbols and filters of the
  [streaming guide](https://docs.traderspost.io/developer-resources/public-api-streaming).
- **A TradersPost Paper account streams quotes, like any other account.** It is listed in `Hello::accounts()` with `channels` `["quotes"]` only
  (`broker_slug` `traderspost`), and its quotes arrive tagged with its `connection_account_id` (`Quote::source()`), for `accounts: 'all'` or the
  account named by its id. A token whose only streamable account is a Paper account (with `stream:market`) gets a market-only session. A token with
  no connection at all gets one too, with `accounts` empty. TradersPost's own feeds stay available by name: `Hello::sources()` lists them
  (`massive`, `traderspost`), and `Subscription::quotes(['AAPL'], sources: ['massive'])` reads one (a subscription that names only `sources` sends no
  `accounts`; add `accounts: 'all'` to read both). `Subscribed::sources()` lists each feed with its `state`, `Quote::source()` says where a quote came
  from, and `SourceStatus` tells when a feed is down.
- **Orders and positions need a broker account that streams** (a broker's own paper account works). A TradersPost Paper account carries quotes only,
  and naming it for `orders()` or `positions()` is refused by the gateway (`insufficient_scope`), so poll the REST orders and positions for it. A session with
  no trading endpoint (the token lacks `stream:trading`, or none of its accounts carries orders and positions) makes a stream that subscribes to `orders()`,
  `positions()` or `trade()` end with a `StreamException` (`StopReason::NoScope`, endpoint `trading`, "The session has no trading endpoint ...") instead of waiting.
  A token with only `stream:trading` and nothing that streams orders or positions gets no session: `422` `no_streamable_accounts`, as a `ValidationException`.
- Messages are `Hello`, `Subscribed`, `Quote`, `OrderEvent`, `PositionEvent`, `Snapshot`, `AccountStatus`, `SourceStatus`,
  `AccessChanged`, `Goodbye`, `ErrorMessage`, `Connecting`, `Connected`, `Reconnecting`, `Closed`, `Reconnected` (these six are made by the SDK) and `Unknown`. A message type or field the SDK does not
  know never ends a stream: it is an `Unknown`, or just in `$message->raw`. Decimals stay strings, as in the REST API.
- The stream opens a new session for every connection (a ticket works once; a stream on both endpoints shares the session of its first two connections, so it opens one), subscribes after every `hello`, pings every 20 seconds,
  replaces a connection that was silent for 60 seconds, renews the session before it ends without dropping the socket, and reconnects
  with a back-off (1, 2, 4 ... 30 seconds plus jitter, and never less than one second, even after a clean close or a `goodbye` of 0 ms) that honours `goodbye.reconnect_after_ms` and `Retry-After` as a minimum. The back-off starts again only after a connection stayed up for 30 seconds. A session is renewed at most once a second. After a reconnect you
  get a `Reconnected`, then the new snapshots: replace what you hold.
- Connection state arrives as messages too, made by the SDK (all extend `StateMessage`): `Connecting(attempt)` before every try,
  `Connected(connection)` once the server said `hello`, `Closed(code)` when a connected socket ends, and `Reconnecting(attempt, delay,
  closeCode, reason)` before every wait, **including when the session could not be opened** (a 503, a refused connection), so a stream
  that cannot connect is never silent. `attempt` counts from 1 and starts again after a connection that stayed up.
- Close code 4410 (idle) ends the iteration. 4403 (access removed), 4400 (protocol error) and 4409 (replaced by a newer connection)
  throw a `StreamException` with the `reason`, after the messages already read; `new StreamOptions(reconnectOnReplaced: true)` reconnects
  after 4409 instead. A session that cannot be opened for good (bad token, no scope, streaming not enabled) throws the `TradersPostException`. A WebSocket upgrade refused with a 4xx other than 408 and 429 throws a `StreamException` with `StopReason::Refused`, except a 401 (an expired ticket), which gets exactly one more try with a fresh session: a second 401 in a row ends the stream, and the count starts again after a connection that reached `hello`.
- `$stream->stop()` or the `Cancellation` you pass to `messages()` ends the loop, closes the sockets and interrupts any back-off at once.
- The queue between the socket and your loop is bounded (`StreamOptions::$queueSize`, 1000). A loop that cannot keep up stops the socket
  being read; the server then cuts the connection (4509) and the stream reconnects with fresh snapshots. Nothing is dropped without a
  `Reconnected`.
- A token or ticket is never in an exception message.
- The session calls (at each connection and renewal) go through amphp/http-client, so they never block the loop: pings, the silence
  watchdog and the other endpoint keep running while one is pending. They send your `Client`'s token, base URL and User-Agent, and follow
  the same exceptions. A failed session call is not retried by the call: the stream's own back-off opens the next session, under a new
  `Idempotency-Key`. A `Client` built with your own PSR-18 `httpClient` is not used for them: for a proxy
  or a private CA pass an `Amp\Http\Client\HttpClient` as the `httpClient` argument of `Stream::open()` (see below). For tests, `Stream` takes a `Connector` and a `Clock`: see `tests/Streaming` for an in-memory gateway.

### Gateway host, private CA and amphp

- **Another gateway host** (a local or staging gateway, a proxy): `new StreamOptions(gatewayUrl: 'https://gateway.internal:8443')` makes
  every socket connect there; the scheme, host and port of the address the session names are replaced and its path is kept. The REST
  calls still go to the client's `baseUrl`.
- **A private CA**, in the three places that make a TLS connection:
  1. the REST calls: the `httpClient` of the `Client`. Guzzle: `new GuzzleHttp\Client(['verify' => '/etc/ssl/internal-ca.pem'])`.
  2. the session calls of a `Stream` (they do not use the `Client`'s `httpClient`), and 3. its WebSocket sockets: one
     `Amp\Http\Client\HttpClient` given as the `httpClient` of `Stream::open()` serves both:

```php
use Amp\Http\Client\Connection\DefaultConnectionFactory;
use Amp\Http\Client\Connection\UnlimitedConnectionPool;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Socket\ClientTlsContext;
use Amp\Socket\ConnectContext;

$tls = (new ClientTlsContext(''))->withCaFile('/etc/ssl/internal-ca.pem');
$amp = (new HttpClientBuilder())
    ->usingPool(new UnlimitedConnectionPool(new DefaultConnectionFactory(connectContext: (new ConnectContext())->withTlsContext($tls))))
    ->build();

$stream = Stream::open($client, [Subscription::trade()], httpClient: $amp);
```

- **A client on amphp or ReactPHP-style fibers.** The default HTTP client of the SDK is Guzzle, which blocks the event loop for the
  length of a call. On amphp pass amphp's own client, through the PSR-18 adapter (`composer require amphp/http-client-psr7`), and wait
  with `Amp\delay` where you wait to repeat a call, so that does not block the loop either:

```php
use Amp\Http\Client\Psr7\PsrAdapter;
use Amp\Http\Client\Psr7\PsrHttpClient;
use GuzzleHttp\Psr7\HttpFactory;

$client = new Client(
    httpClient: new PsrHttpClient($amp, new PsrAdapter(new HttpFactory(), new HttpFactory())),
);
```

  Call the client from inside a fiber (`Amp\async()`, or the main script of a loop run by Revolt). `tests/AmpClientTest.php` runs this.
- **Which exceptions say a write was not sent.** `isRetryable()` of a `ConnectionException` is true for a write only when the client threw Guzzle's
  `GuzzleHttp\Exception\ConnectException` with a curl error that says nothing was sent (connection refused, unresolved host, a TLS
  handshake that failed, a connect timeout). Any other client, amphp's `PsrNetworkException` included, cannot say that, so for its failed
  write `isRetryable()` is false: read the state of the order, or send it again with the same `idempotencyKey`, which is safe whatever happened.
  The SDK repeats nothing either way.

## Versioning

The SDK follows [semantic versioning](https://semver.org/). Before 1.0 a minor version may change the API. The API itself is
versioned in its path (`/v1`); a new member in an answer is not a breaking change, and the models ignore what they do not know.

## Safe trading

- Preview a write before you send it with the `preview...()` method of the operation.
- Send your own `Idempotency-Key` on an order you may repeat from another process: the same key and request answers the first result and places nothing twice.
- Errors are `application/problem+json` (RFC 9457) with a stable `code`.

## Documentation

- [API reference and guides](https://docs.traderspost.io)
- [The `tp` command line](https://github.com/TradersPost/traderspost-cli), for the same API from a terminal

## Licence

Licensed under the [Apache License 2.0](LICENSE).

## About this repository

Most of it is generated by a pinned OpenAPI Generator from the API description and is rewritten on every sync: do not edit
generated files by hand, because a sync replaces them. It is kept in step with the API by pull requests from the TradersPost
team. Report a problem with this SDK by [opening an issue](../../issues); for the API or your account, contact TradersPost support. Security problems: see [SECURITY.md](SECURITY.md).
