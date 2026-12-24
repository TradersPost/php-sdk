# TradersPost PHP SDK

The PHP client for the [TradersPost API](https://docs.traderspost.io). Use it to
read and change your account, strategies, subscriptions, orders and positions from PHP code.

| Property | Value |
|---|---|
| Package | `traderspost/sdk` (Packagist) |
| Requires | PHP 8.1 or newer, any PSR-18 HTTP client (Guzzle is the default) |
| API | `https://api.traderspost.io`, version 1 (`/v1`) |
| Status | **Preview.** Version 0.5.0 is published to Packagist. |

## Install

```bash
composer require traderspost/sdk
```

## Authentication

Every call sends `Authorization: Bearer <token>`. A token is one of:

- a **personal API token**, made in your account settings, for your own account;
- an **OAuth access token**, which a trader's approval gives your app, for the accounts that approved it.

A token acts for one account and carries the scopes it was given. Live trading needs `write:trading:live`; the default scopes
cover reading, configuration and paper trading. Keep tokens out of source control: read them from the environment. When you
pass no token, `new Client()` reads `TRADERSPOST_TOKEN`; with neither, building the client throws a `ConfigurationException`,
and no call ever sends an empty bearer.

**The default API is production.** Unless you point it elsewhere with `baseUrl:`, the client talks to `https://api.traderspost.io`, and a token for a live account trades with real money: set it before you run an example against a
development or staging host, or the token goes to production. The only environment variable the client reads for its
settings is `TRADERSPOST_TOKEN`: no variable changes the address, so a stray one cannot send your token to another server.
A token without `write:trading:live` cannot place a live order whatever the address.

## Sign in with OAuth

An app that acts for other people asks each person to approve it instead of asking for their tokens: the OAuth 2.1 authorization code
flow with PKCE (`S256`), which the API supports with refresh tokens and apps that register themselves. The result is an OAuth access
token for [Authentication](#authentication): the account of the person who approved, and the scopes they approved.
`OAuth` has one call for each step and needs neither a token nor a client. It sends nothing for the steps that need no server.

1. **Make the helpers** with your app: `new OAuth(clientId: $clientId)`. An app is a client id you registered (`$oauth->register($name, $redirectUris)`), or the
   `https` address of a file it hosts (`ClientMetadataDocument` writes it). A server other than production says where its sign-in
   page is: read it with `$oauth->discover()` and give it to the helpers with `$oauth->withMetadata($metadata)`. Reading it checks that
   the server's `issuer` is exactly the address you asked, character for character. The helpers use `https` for every address; plain
   `http` is accepted only for `localhost`, `127.0.0.1` and `[::1]`.
2. **Build the authorization request** with `$oauth->newAuthorizationRequest($redirectUri, $scopes)`: the address to send the person to, the redirect address you
   registered, and the scopes you ask for (`Scope` and `Scope::defaults()`; leave them out and the request names none, which the API reads as the
   two read scopes only; the helpers' default set, which you pass yourself, is read, configuration, paper trading and the two streams,
   never live trading). It returns `url`, `state` and `codeVerifier`. Keep the state and the
   code verifier on your server, in the person's session, **never in the address or the browser**.
3. **Send the person to the address.** They sign in to TradersPost and approve or refuse.
4. **Read the redirect** with `OAuth::parseCallback($callbackUrl, $state, $issuer)`: it gives the code only when the state is the one you kept and the answer
   comes from the authorization server you asked (the `iss` of RFC 9207). A redirect that repeats `state`, `iss` or `code` is refused.
   When the person said no, or anything is wrong, it raises `OAuthException`, and the code is not used.
5. **Trade the code for tokens** with `$oauth->exchange($code, $redirectUri, $codeVerifier)` and the code verifier. A code works once: using it twice is an
   `invalid_grant` that also revokes the tokens it gave. If the call ends without an answer (a connection or timeout error, or a call
   you cancelled or aborted), or with an answer that cannot be used (a proxy's 5xx, not JSON, too large), the server may already have
   spent the code: start the sign-in again rather than send it twice.
6. **Use the access token** as the token of the client, where you would pass a personal API token ([Authentication](#authentication)).
7. **Renew it** with `$oauth->refresh($refreshToken)` before it ends (`$tokens->expired($marginSeconds)`, the margin in seconds says when). The refresh token changes at each renewal:
   **store the new one**, and keep the tokens like passwords. A renewal may ask for fewer scopes than the approval gave, never more.
   A renewal that ends without an answer (a connection or timeout error, or a call you cancelled or aborted), or with an answer that
   cannot be used (a proxy's 5xx, not JSON, too large), may already have spent the old refresh token, and sending a spent one again
   revokes the whole grant: sign the person in again instead of retrying with it.
   A program that renews by itself (a token provider) therefore forgets the refresh token before it sends it, and keeps the new tokens in
   memory before it stores them, so a failure of either step never sends a spent token. It lets a renewal that has started finish and
   keeps its tokens, also when the caller that needed them gives up or the program is about to end.
   Programs that share one stored token need a lock that all of them take. Under it, each reads the stored tokens again and renews only
   if those have expired. It stores them **without** the refresh token before it sends it, so none is there to be sent twice, and stores
   the new tokens before it lets the lock go. If the renewal fails, it leaves the refresh token out of the store: every request is a program of its own, so nothing would remember that the token was tried. A program that finds no refresh token signs the person in again.

The tokens come back as `TokenSet`. The SDK does not store them, does not renew them by itself and does not listen for the
redirect: your app does, in the way its kind of app does it (a web page, a command line tool on a loopback address, a private-use
address scheme on a phone). Printing a `TokenSet` or turning it into JSON leaves the
tokens out on purpose (`serialize()` refuses it too), so store the access token, the refresh token, the expiry and the scopes yourself
(in an encrypted store, like a password) and rebuild the `TokenSet` from them with `new TokenSet($accessToken, 'Bearer', $refreshToken, $scopes, $expiresAt)`.
The default client uses curl (`ext-curl`, now a requirement of the package), so the timeout covers the whole request, headers included (not a `tokenProvider`), and an answer over 1 MiB is refused as it arrives. PHP 8.2 and later hide the arguments that carry secrets from stack traces; PHP 8.1 ignores that, so keep `zend.exception_ignore_args=On` (the production default) there.

**A server-side app with a secret** (a confidential app) passes it to the helpers (`clientSecret: $secret` (sent in the body; add `clientAuth: ClientAuthMethod::CLIENT_SECRET_BASIC` for HTTP Basic)), which send it in the body of the
token request, or as HTTP Basic when you choose that: never both. Keep the secret out of source control, as for a token. A public app (a program people
install, a single-page app) has no secret and relies on PKCE.

**Errors.** Every refusal of an OAuth endpoint is `OAuthException`, and it is not an error of a call of the API. It carries
`errorCode`, `description`, `status`, `retryAfter` and `challenge`: `invalid_grant` (a code or refresh token that is used, expired or revoked: sign the person in again),
`invalid_client` (a wrong secret), `invalid_scope`, `invalid_target`, and `temporarily_unavailable` with the wait it asks for when the
token endpoint's limit of 30 requests a minute for each app and address is passed. A server that cannot be reached is the connection or
timeout error of the SDK, as for any call. The helpers never follow a redirect, because a token request carries a secret: an answer that is
a redirect is a `bad_response`. If you give the helpers your own HTTP client, it must not follow redirects either.

```php
<?php

// The sign-in of an app, step by step, against a stand-in server: the credentials are made up and nothing leaves this program.
// In your app, leave out `httpClient:`, keep the state and the code verifier in the person's session between steps 2 and 4, and send the
// person to `$request->url`.
// Run: php examples/oauth.php

require __DIR__ . '/../vendor/autoload.php';

use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use TradersPost\Client;
use TradersPost\Exception\ConnectionException;
use TradersPost\Exception\TimeoutException;
use TradersPost\OAuth\OAuth;
use TradersPost\OAuth\OAuthException;
use TradersPost\OAuth\Scope;

// Answers the token endpoint like the real one: a code works for the first token, a refresh token renews it.
$fakeServer = new class () implements ClientInterface {
    private int $issued = 0;

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        ++$this->issued;

        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'access_token'  => 'example-access-' . $this->issued,
            'token_type'    => 'Bearer',
            'expires_in'    => 3600,
            'refresh_token' => 'example-refresh-' . $this->issued,
            'scope'         => 'read:account read:trading',
        ], JSON_THROW_ON_ERROR));
    }
};

$redirectUri = 'https://app.example/callback';
$issuer      = 'https://api.traderspost.io';

// 1. Make the helpers with your app. They need no token and no client.
$oauth = new OAuth(clientId: 'my-app', clientSecret: 'fake-client-secret', httpClient: $fakeServer);

// 2. Build the authorization request: keep state and code verifier on your server (in the person's session), send the person to url.
$request = $oauth->newAuthorizationRequest($redirectUri, Scope::defaults());
$session = ['state' => $request->state, 'codeVerifier' => $request->codeVerifier];

echo 'send the person to ', $request->url, "\n";

// 3. The person approves, and the server sends them back to $redirectUri. Here is that address, made up.
$callback = $redirectUri . '?code=example-code&state=' . rawurlencode($session['state']) . '&iss=' . rawurlencode($issuer);

try {
    // 4. Read the redirect: the code comes only when the state is yours and the answer is from the server you asked.
    $code = OAuth::parseCallback($callback, $session['state'], $issuer);

    // 5. Trade the code for tokens. A code works once.
    $tokens = $oauth->exchange($code, $redirectUri, $session['codeVerifier']);

    // 6. Use the access token: it acts for the person who approved, within the scopes they approved.
    $client = new Client($tokens->accessToken);

    echo 'signed in with ', implode(' ', $tokens->scopes), '; the client is a ', $client::class, "\n";

    // 7. Renew when the access token is (nearly) expired, and store the new refresh token: it changes at each renewal. The margin is in
    // seconds; this one is larger than the 3600 s of the fake token, so the example takes the renewal path (use a minute or so in your app).
    if ($tokens->expired(7200) && $tokens->refreshToken !== null) {
        $tokens = $oauth->refresh($tokens->refreshToken);

        echo 'renewed, with ', implode(' ', $tokens->scopes), "\n";
    }
} catch (OAuthException $e) { // the person said no (access_denied), a wrong state, a refused code
    fwrite(STDERR, $e->errorCode . ': ' . $e->description . "\n");
    exit(1);
} catch (ConnectionException | TimeoutException $e) { // no answer
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
```

[`examples/oauth.php`](examples/oauth.php) runs against a fake HTTP client, so it sends nothing.

**A token that changes while the program runs.** `tokenProvider:` takes the place of `token:`: the client calls it before every
request and before every streaming session, keeps no value and refreshes nothing. Keep the `TokenSet`, refresh it when it has
`expired()` and return `accessToken`. A refresh token works once, and sending a spent one revokes the grant: forget it before
you send it (a refresh that fails may have spent it, so the person signs in again), and keep the new tokens in memory before you
store them (a store that fails leaves the program with the good ones). Processes that share one token (the usual case with
PHP-FPM) need more than the example below: a lock that all of them take, around these steps. Under the lock, read the stored
tokens again, and refresh only if those have expired too. Save them without the refresh token, send it, save the new tokens,
then let the lock go. Without the second read, a process that waited for the lock sends the token it loaded before, which
revokes the grant. If the refresh fails, leave the token out of the store (nothing in PHP-FPM remembers that it was tried): the
person signs in again.

```php
use TradersPost\OAuth\TokenSet;

$unsent = $tokens->refreshToken; // the refresh token that was never sent

$client = new Client(tokenProvider: function () use ($oauth, &$tokens, &$unsent, $save): string {
    if ($tokens->expired(60)) {
        $spent  = $unsent ?? throw new RuntimeException('Sign in again: there is no refresh token that is safe to send.');
        $save(new TokenSet($tokens->accessToken, $tokens->tokenType, null, $tokens->scopes, $tokens->expiresAt)); // stored without it
        $unsent = null; // never sent twice
        $tokens = $oauth->refresh($spent); // in memory first
        $unsent = $tokens->refreshToken;

        try {
            $save($tokens); // your storage
        } catch (Throwable $error) {
            error_log('The new tokens are not stored: ' . $error->getMessage());
        }
    }

    return $tokens->accessToken;
});
```

With fibers (amphp, a stream) several of them can want a token at once, and the client above is not made for that: when `$save`
waits on the event loop, they all send the same refresh token, and the grant is revoked. Programs with fibers use this one instead.
Run one refresh in a fiber of its own and have every caller wait for it: a caller that is cancelled, or
whose stream closes, stops waiting, and the refresh keeps running. Stopping to wait does not stop a call:
a REST call still goes out once the token arrives, so do not take an order you gave up waiting for as one that was not placed.

```php
use TradersPost\OAuth\TokenSet;

use function Amp\async;

$unsent     = $tokens->refreshToken; // the refresh token that was never sent
$refreshing = null;                  // the refresh that is running, which every caller waits for

$client = new Client(tokenProvider: function () use ($oauth, &$tokens, &$unsent, &$refreshing, $save): string {
    if ($tokens->expired(60)) {
        $refreshing ??= async(function () use ($oauth, &$tokens, &$unsent, &$refreshing, $save): void {
            try {
                $spent  = $unsent ?? throw new RuntimeException('Sign in again: there is no refresh token that is safe to send.');
                $save(new TokenSet($tokens->accessToken, $tokens->tokenType, null, $tokens->scopes, $tokens->expiresAt)); // stored without it
                $unsent = null; // never sent twice
                $tokens = $oauth->refresh($spent); // in memory first
                $unsent = $tokens->refreshToken;

                try {
                    $save($tokens); // your storage
                } catch (Throwable $error) {
                    error_log('The new tokens are not stored: ' . $error->getMessage());
                }
            } finally {
                $refreshing = null;
            }
        });
        $refreshing->await();
    }

    return $tokens->accessToken;
});
```

Before the program ends, a stream's `stop()` included, wait for a refresh that is still running: one cut off half way leaves your store
without a refresh token, so the person signs in again.

```php
try {
    $refreshing?->await();
} catch (Throwable $error) {
    error_log('The refresh failed, so the person signs in again: ' . $error->getMessage());
}
```

A provider that throws or returns an empty token fails the call with a `TokenProviderException` (a `ConfigurationException`, with what your
code threw as `getPrevious()`) before anything is sent, so a write is never of unknown outcome because of it. A stream that has never connected ends
with that exception; once it has connected, a reconnect or a renewal asks the provider again after its back-off. A stream calls the provider on
its event loop, so a provider that blocks for long holds the stream up. `timeout` does not bound a provider on a REST call either.

**A client of your own** (`httpClient:`) must not reuse a connection for these calls (with curl, `CURLOPT_FRESH_CONNECT`): curl sends a
request again when a kept connection dies, and a refresh token or code that arrives twice revokes the grant.

**A private certificate authority.** `new OAuth(caFile: 'ca.pem')` takes the same option as the client.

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
[`examples/dry-run-order.php`](examples/dry-run-order.php) lists strategies, then previews an order.

## The client

`new TradersPost\Client()` is the entry point. It has one method per group of the API (`account()`, `brokers()`, `connectionAccounts()`, `connections()`, `options()`, `orders()`, `positions()`, `quotes()`, `signals()`, `strategies()`, `streaming()`, `subscriptions()`, `tickers()` and `trades()`) with one method per operation, named for what it does: the name the `tp` command line gives the operation.

Path parameters come first; everything after them (a body, a filter, `idempotencyKey`, `options`) is best passed as a named argument, in camelCase, so `list(owned: true)` is part of the API.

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

Requests and responses are the models of `TradersPost\Model` (`StrategyList`, ...). A model is built with named arguments (a field left
out is not sent; to clear a setting in a change, such as `new UpdateStrategyInput(stopLossType: null)`, name it with `null`) and every getter returns `null` for a field that is not there. Decimal amounts such as `quantity` and prices are
**strings**, so nothing is rounded on the way. `TradersPost\Client` and the resources (`TradersPost\Resource\StrategiesResource`, ...) are
plain, non-final classes that implement `TradersPost\ClientInterface` and `TradersPost\Resource\StrategiesResourceInterface`, ...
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
    tokenProvider: null,                       // in place of token: returns the current access token
    caFile: null,                              // a PEM bundle, for a private certificate authority
);
```

- `httpClient` is any [PSR-18](https://www.php-fig.org/psr/psr-18/) client: your Guzzle client (with its proxy, TLS or middleware
  settings), Symfony's `Psr18Client`, or a test double. It keeps its own timeouts: `timeout` applies only to the default client.
  It bounds the HTTP request, never your `tokenProvider`: give a provider that calls out its own timeout.
  `caFile` is used by the default client and by streams; a client you give keeps its own TLS settings.
  A client you give must not follow redirects: a redirect could send a write, or your token, to another address (the default client
  follows none). Symfony's client follows them unless you make it with `max_redirects: 0`.
  It must not retry either (no Guzzle `Middleware::retry`, no `RetryableHttpClient`): it would repeat an order behind your back, and the
  SDK sees only its last attempt. For the same reason a write that fails on a client you give is always of unknown outcome: only the
  default client can say it was not sent.
  `print_r()` and `var_dump()` of a client or a resource leave your HTTP client out; `var_export()` and an `(array)` cast still show what
  it holds, such as a proxy password.
  The package still installs Guzzle, because it is the default client and the generated code builds on its interfaces.

The same in every SDK:

- **Token.** Pass it as `token:`, or set `TRADERSPOST_TOKEN`; [Authentication](#authentication) says what happens with neither.
- **Production by default.** The client calls `https://api.traderspost.io` unless you set `baseUrl:`; [Another environment](#another-environment-development-and-testing) shows the options and the opt-in helper that read an address.
- **Gateway.** `gatewayUrl:` moves the streams only (a path on it, such as a proxy at `/tp`, is kept in front of the stream path); left out, a stream connects to the address its streaming session names. The ticket is sent to that host: name only one you trust.
- **Timeout.** 30 seconds by default, for the headers and the body of one request.
- **Sharing.** A client holds no state that a call changes, so create one and reuse it for every call of the process. PHP closes the connections when the client is destroyed; there is nothing to `close()`.

## Types

Requests and answers are typed models. In every SDK ids are strings (a broker's order id is not a UUID: pass a model's `id` back as it
is), decimal amounts such as prices and quantities are strings in the answers, so no digit is lost, and a value the API adds to an enum
later never fails reading an answer ([Versioning](#versioning)). How a request writes a decimal is under [Decimals](#decimals). PHP spells the rest as follows.

- Pass what a model's `getId()` returned straight back (`$client->orders()->get($accountId, $order->getId())`).
  The getters of a model are nullable, so a strict static analyser asks you to check for `null` first.
- For an enum value this version of the SDK does not know (see Versioning), `$model->hasUnknownValue('asset_class')` is true and
  `$model->rawValue('asset_class')` is the string the server sent.
- Parameters that take a comma separated list (`symbols`, `assetClasses`) also take an array: `symbols: ['AAPL', 'MSFT']`. An empty
  list or string is refused with an `InvalidArgumentException` before anything is sent, so a filter that came out empty never
  means everything: pass `null` to leave a filter out. The
  `start` and `end` of a `dateRange: DateRange::CUSTOM` take a `DateTimeInterface` (sent as RFC 3339) or an RFC 3339 string. The
  `id` of an object that another one hangs on is named for it (`orders()->list($connectionAccountId)`). A body you leave out is sent as `{}`.
- Types named `...Written`, `...Previewed` and `...Outcome` are the wrappers of a dry run: the client returns the result or the preview
  itself, so you never name them. They are marked `@internal`; PHP cannot enforce that (a static analyser or your IDE does), so do not type against them.

## Another environment (development and testing)

A client talks to production unless you say otherwise ([Authentication](#authentication)). Pointing it elsewhere is always explicit, in one of
three ways, and the SDK never reads an address from the environment on its own.

1. **Options**: `baseUrl:` for the API and `gatewayUrl:` for the stream gateway (see [Configuration](#configuration)).
2. **The opt-in helper** `Client::fromEnv()` reads `TRADERSPOST_TOKEN`, `TRADERSPOST_BASE_URL` and `TRADERSPOST_GATEWAY_URL`, and nothing else, when you call it. An argument you pass wins over its variable. An empty variable counts as unset. It is for development, tests and the CI of your own app; a customer-facing app uses the plain constructor.
3. **A private certificate authority** (a development stack with its own CA): the HTTP clients must trust that CA: see [Gateway host, private CA and amphp](#gateway-host-private-ca-and-amphp). Both the REST calls (Guzzle `verify`) and the stream (session call and WebSocket socket, one amphp `HttpClient`) are tested against local TLS servers signed by a throwaway CA.

Trust the CA rather than turning certificate verification off: the token travels in every request.

```php
<?php

// Points the client at a development or staging stack with a private certificate authority. Nothing here runs against the API.

require __DIR__ . '/../vendor/autoload.php';

use GuzzleHttp\Client as Guzzle;
use TradersPost\Client;
use TradersPost\Streaming\StreamOptions;

// 1. Options: the address is only ever what you pass. The REST calls trust the CA through the HTTP client you give.
$client = new Client(
    token: 'tp_pat_dev',
    baseUrl: 'https://api.dev.example.test',
    gatewayUrl: 'wss://stream.dev.example.test',
    httpClient: new Guzzle(['timeout' => 30.0, 'verify' => '/path/to/dev-ca.pem']),
);

// 2. For development, tests and the CI of your own app: the variables TRADERSPOST_TOKEN, TRADERSPOST_BASE_URL and TRADERSPOST_GATEWAY_URL,
//    read only when you call fromEnv (an argument still wins; an empty variable is not set).
$fromTheEnvironment = Client::fromEnv(httpClient: new Guzzle(['timeout' => 30.0, 'verify' => '/path/to/dev-ca.pem']));

// 3. For one stream only, the gateway option wins over the client's gatewayUrl. A path on a gateway is kept as a prefix.
$options = new StreamOptions(gatewayUrl: 'wss://stream.dev.example.test/tp');
```

## Pagination

A list call answers one page: `getData()` holds the items and `getPagination()->getNextCursor()` the cursor of the next page. To walk every item without handling cursors, use the `listAll` twin of a list method (`$client->strategies()->listAll(...)`, `$client->subscriptions()->listAll(...)`, ...), which takes the same filters and returns a `Generator` over the items of every page. It requests a page only when the loop needs one, so you can stop early and the requests stop with you: nothing is read ahead, and no helper collects everything (each page is one request, so you decide how many to make). It keeps the filters you set, `limit` sets the size of a page, and the walk ends when the API says there is no next page or a page repeats its cursor. An error from the API throws from the loop. Quotes and the expirations and strikes of options are not paged, so there is no next page to ask for: a call quotes at most 25 symbols, and strikes are the 12 rows nearest the current price unless you ask for more (200 at most).

```php
foreach ($client->strategies()->listAll(owned: true, limit: 100) as $strategy) {
    echo $strategy->getName(), "\n";
}
```

To walk the pages yourself, pass `cursor:` to `list()` with the `next_cursor` of the page before.

## Per-call options

The options of a call apply to that call only; the client is untouched.

The last argument of every operation, `options: new RequestOptions(...)`, sets what one call needs and nothing else:

| Option | Meaning |
|---|---|
| `timeout:` | This call's deadline, for the headers **and** the body, instead of the client's. In seconds. It is enforced when the client sends through Guzzle (the default, or a Guzzle client you give); another PSR-18 client keeps its own timeouts. It does not bound a `tokenProvider`: one that blocks holds the call up. |
| `idempotencyKey:` | A write only: the key this call is sent with, instead of the random one. A read or a preview given one is an invalid-argument error, since a key means nothing there. A read or a preview refuses it with an `InvalidArgumentException`. |
| `headers:` | Extra request headers for this call (a trace id). `Authorization`, `Content-Type`, `Accept`, `User-Agent` and `Idempotency-Key` are the SDK's (add to the User-Agent with the client's own option): naming one is an invalid-argument error, and nothing is sent. Naming one of them is an `InvalidArgumentException`. |
| `onResponse:` | A callback that receives the status, the headers and the request id of the final answer, an error answer included. It receives the response and the request of this call, after the client's own `onResponse`. |
| Cancelling: none | PHP has no standard cancellation handle: stop a call with its `timeout`. |

```php
use TradersPost\RequestOptions;

$orders = $client->orders()->list(
    $connectionAccountId,
    options: new RequestOptions(
        timeout: 5.0,                            // seconds for this call, instead of the client's
        headers: ['X-Trace-Id' => 'abc-123'],    // extra headers; never Authorization, Content-Type, Accept, User-Agent or Idempotency-Key
        onResponse: fn ($response, $request) => null,   // sees the answer of this call, after the client's own onResponse
    ),
);

$client->strategies()->enable($id, options: new RequestOptions(idempotencyKey: 'my-key'));
```

`listAll()` passes the options to every page request. There is no per-call retry option: the SDK never retries.

## Dry runs

An operation that changes something and can be previewed comes as two methods: `enable()` does it and answers what
it came to, and `previewEnable()` sends the same request as a dry run (`dry_run=true`), changes **nothing** and answers
what the call would do. The API wraps a dry run as `{dry_run, result, preview}`; the SDK takes the member out for you, so a preview
is a model of its own (such as `StrategyTogglePreview`), never an envelope you have to take apart. A preview needs the same scopes
as the write. It changes nothing, so it takes no idempotency key.

```php
$preview = $client->strategies()->previewEnable('strategy-id');

foreach ($preview->getWouldChange() ?? [] as $strategy) {
    echo 'would enable ', $strategy->getName(), "\n";
}

$result = $client->strategies()->enable('strategy-id');
echo $result->getChanged() ? "enabled\n" : "was enabled already\n";
```

A preview takes no idempotency key: it sends none of its own, and a `RequestOptions` with an `idempotencyKey` passed to one is refused with an `InvalidArgumentException` before anything is sent.
[`examples/dry-run-order.php`](examples/dry-run-order.php) previews an order and handles the errors.

## Errors

Every failed call throws a subclass of `TradersPost\Exception\TradersPostException`; catch that one to catch them all.

API errors share the branch `ApiErrorException`, with a subclass for each status in the table below; any other status is `ApiErrorException` itself, so no refusal is lost. Connection, timeout, configuration and invalid-argument errors are outside that branch: no whole answer arrived, or nothing was sent.

| Status | Exception | When |
|---|---|---|
| 400 | `BadRequestException` | the request is malformed (a cursor that is not one, a body that is not JSON) |
| 401 | `AuthenticationException` | the token is missing, wrong, expired or revoked |
| 402 | `PaymentRequiredException` | the plan does not include it |
| 403 | `PermissionException` | the token lacks a scope (`requiredScopes()` names them), or the account may not do this |
| 404 | `NotFoundException` | there is no such thing on this account |
| 409 | `ConflictException` | the call conflicts with the state, or its `Idempotency-Key` is in use by a call still running (`idempotency_in_progress`) |
| 422 | `ValidationException` | a value is refused: `errors()` lists each field and why; the list is empty when the whole request is refused (`order_refused`, `idempotency_key_reused`), so switch on the code |
| 429 | `RateLimitException` | too many requests; `$retryAfter` says how long the API asks to wait |
| 5xx | `ServerException` | the API or a broker behind it failed |
| any other (405, 410, 413, ...) | `ApiErrorException` itself | a refusal without a kind of its own |
| none | `ConnectionException` | no whole answer arrived: refused, reset, cut off, DNS, TLS |
| none | `TimeoutException` | the deadline passed, before the headers or while the body was read |
| none | `ConfigurationException` | the client was built without a token, or with an option that cannot work: nothing was sent |
| none | `InvalidArgumentException` | an argument the client refuses before sending it: nothing was sent |

```php
use TradersPost\Exception\ApiErrorException;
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
} catch (ApiErrorException $e) {
    error_log($e->problemCode . ' ' . $e->requestId . ' ' . $e->getMessage());
} catch (TradersPostException $e) {
    error_log($e->getMessage()); // no answer, a timeout, an argument the SDK refused
}
```

What an error holds (the status, the headers, the body and the problem only when the API answered):

| Member | Holds |
|---|---|
| `$status` | the HTTP status (`getCode()` too) |
| `$problemCode` | the API's stable problem code (`not_found`, `validation_failed`, `rate_limited`, ...): switch on it, not on the message |
| `getMessage()` | what happened in a sentence: the problem's `detail`, else its `title`. It never holds anything else of the answer. |
| `$problem` | the parsed `application/problem+json` body |
| `$requestId` | the id to quote to TradersPost support (the problem's, else the `X-Request-Id` header) |
| `$retryAfter` | how long the API asked to wait, from `Retry-After` as seconds or as an HTTP date (a float of seconds; `null` when absent) |
| `$headers` | all the headers of the answer |
| `$body` | the body of the answer, not parsed |
| `$idempotencyKey` | for a write, the `Idempotency-Key` it was sent with (yours, or the one the SDK made), also when no whole answer came; `null` for a read |
| `isRetryable()` | advice: whether sending the same call again is safe (below) |
| `$outcomeUnknown` | whether a write may have been applied (below) |

`$status`, `$problemCode`, `$problem` (a `TradersPost\Model\Problem`), `$requestId`, `$retryAfter`, `$headers` and `$body` are on `ApiErrorException` and its subclasses; `$idempotencyKey` (`null` for a read), `isRetryable()` and `$outcomeUnknown` are on every exception, and `getPrevious()` is the cause of a `ConnectionException` or a `TimeoutException`. `ApiErrorException` also has `isKeyKept()`: true when the API kept the `Idempotency-Key` of the failed call: the same key is then refused with a `409`, so read the state first and only then send the call again, with a new key. `ValidationException::errors()` returns a `FieldError` (`getField()`, `getMessage()`) for each refused field and a `SignalError` for a refused signal; it is empty for a business refusal such as `order_refused`: see `$problemCode`. A `BadRequestException` (400) is, for example, an invalid cursor; `ValidationException` (422) is its sibling, not a subclass, so catch both when you want every refusal of a request.

`$body` is the body of the answer as it came, with two exceptions: a success of `getWebhook()`, `rotateWebhook()` or a streaming session holds a secret, so no error keeps it (the message says it was left out), and an error answer that cannot be unpacked has an empty one. No message repeats body text of a success.

What the SDK cannot hide from a dump: what your own code holds. The request your `onResponse` callback gets carries the `Authorization` header, so what the callback throws can hold the token in its trace; so can what your own functions were called with, and what your own HTTP client logs or raises (the SDK keeps only the class, message and cURL number of its errors, with the token masked). On PHP 8.1, which ignores `#[\SensitiveParameter]`, the trace of an exception holds the arguments of its calls, tokens and secrets among them, unless `zend.exception_ignore_args` is on.

`ConnectionException` means that no whole answer arrived: an answer may have begun and been cut off. An error answer (a status from 300 on) that arrived whole and only cannot be unpacked is not one: it is the error of its status, with an empty `$body`, and after a write that answered `5xx` its outcome is unknown.

`ConnectionException`, `TimeoutException`, `ConfigurationException` and `InvalidArgumentException` are not `ApiErrorException`s: they have no status. A `ConfigurationException` is raised by `new Client()` for a missing token, both a token and a `tokenProvider`, or an option out of range (its subclass `TokenProviderException` by a call, when the provider throws or gives no token), an `InvalidArgumentException` for an argument that is out of range or incomplete.

`retryable` is advice only: the SDK never retries a call, you decide. **`outcome_unknown`** is true only for a write that may have been applied and for which there is no definitive answer: a problem body that says `outcome_unknown: true` marks a write so on any status, a `4xx` included, as is a write answered `409` `idempotency_in_progress` (or a `409` whose body names no code), and a read and a preview never are; [Retries and idempotency](#retries-and-idempotency) says when, and what to do then.

## Retries and idempotency

**The SDK never retries a call: handle a failure yourself.** One call is one request: no repeat, no backoff, no sleeping on `Retry-After`, and no
option to turn retries on. Whether to repeat a call, when and how many times is yours to decide. A timeout, a `429`, a `5xx` or a lost connection
fails the call at once with an error (`TradersPostException`), and it holds what you need to decide (see [Errors](#errors)). A `ConnectionException` or a `TimeoutException` (no whole answer arrived) has the cause in `getPrevious()`: a `TransportError` with the class, message and cURL error number of what the HTTP client threw, not that exception itself, which holds the request and your token. Whatever your HTTP client raises for a write before an answer, an error of its own or of this SDK, is such a `ConnectionException` (a `TimeoutException` when it says it timed out) with `$outcomeUnknown` true, unless the default client's cURL proves nothing was sent (a client you give cannot prove it). For a read or a preview `$outcomeUnknown` is false: a PSR-18 client's exception is the same two classes, and anything else it raises is not turned into a `ConnectionException`. The timeout covers
the whole answer, headers and body.

Every write (`POST`, `PUT`, `PATCH`, `DELETE`) carries an `Idempotency-Key`: a random UUID for each call, or yours (`enable($id, idempotencyKey: 'my-key')`). The error of a
failed write names the key it was sent with (`$e->idempotencyKey`). To repeat a write, send it again with the **same** key: the API answers the first
result if the call was applied and applies it once if not, so nothing is done twice. A new key is a new call. The API keeps a key for 24 hours and answers a
repeated key with the first result and the header `Idempotent-Replayed: true`. One answer is not repeated in full: the new URL of a rotated
strategy webhook is a secret, so a repeated key of that call says the rotation was applied and leaves the URL out, and the SDK reports it as an
error with the code `secret_not_replayed`. Read the URL with `$client->strategies()->getWebhook($id)`; do not
rotate again with a new key, which replaces the URL again. A call that failed before anything was applied does not use its key up. When
the answer says the key is kept (`Idempotency-Key-Kept: true`) the call may have been applied: the same key is refused with a `409`
`idempotency_in_progress` until the first call is settled, so read the state first. A missed order is better than a duplicate one.

```php
use TradersPost\Exception\RateLimitException;

try {
    $client->strategies()->enable($id);
} catch (RateLimitException $e) {
    sleep((int) ceil($e->retryAfter ?? 1.0));                               // the wait is yours: the API asked for $e->retryAfter seconds
    $client->strategies()->enable($id, idempotencyKey: $e->idempotencyKey); // the same key: the write is applied at most once
}
```

Any answer to a rotation that holds no URL, a repeated key or not, is an `ApiErrorException` with `$problemCode` `secret_not_replayed`.

`isRetryable()` is **advice only**, and the SDK never acts on it. It is true only where repeating the same call (a write: with the same idempotency key)
is safe:

- A read: after a `429`, `502`, `503` or `504`, and when no whole answer came (a timeout included).
- A write: only after a `429`, after a `503` that carries `Retry-After` and does not say `outcome_unknown` or `Idempotency-Key-Kept: true`, and after a
  connection that failed before the request was sent (host not found, connection refused).
- A write that reaches a broker (placing, modifying or cancelling an order, cancelling all orders, closing a position, closing all positions, and the
  previews of them): only after a `429` (the API's own rate limit, nothing reached the broker) or a connection that failed before the request was sent,
  never after a `503`.
- It is false for a write after a bare `502`, `503` or `504`, a timeout, a lost connection or a body that stalled (it may have been applied: read the
  state, then decide), and for every other `4xx`.

`$outcomeUnknown` is true only for a **write** that may have been applied, with no definitive answer. A problem body that says
`outcome_unknown: true`, or an answer with `Idempotency-Key-Kept: true`, marks a write unknown on **any** status, a `422` or a `500` included. It is also true for a write after a timeout, a lost connection or a
stalled body once the request was sent, a success answer that cannot be read, a `408`, or a bare `502`, `503` or `504` (a `503` without `Retry-After`); a `500` or any other `5xx` never counts on its own for a write that does not reach a broker. For a write
that reaches a broker (the list above) any `5xx` (`500`, `502`, `503` with or without `Retry-After`, `504`) and a `408` leave the outcome unknown,
whatever `Retry-After` or the body say: the API cannot tell whether the order reached the broker. A `5xx` whose
compressed body cannot be read leaves any write of unknown outcome, also with `Retry-After`: the unread body may have said so. It is never true for a read or a preview (a dry run
changes nothing), whatever the answer says, nor for a failure before the request was sent, nor for a `429` or another `4xx` whose body and headers do not say it
(one exception, below), and never together with the advice to retry. **When the
outcome is unknown the call may have been applied: read the state, or repeat it with the same idempotency key; never repeat it with a new key.**

The exception is a write answered `409` `idempotency_in_progress`, or a `409` whose body names no code: its outcome is unknown too, because the answer does not say whether the first
call was applied. That code comes when a key is used again while the first call is still running (also when the HTTP library underneath sent the same request
a second time over a connection that had died), or when the key was kept by a call that may have been applied. With `Retry-After` the first call is
still running: wait that long and send the same request with the same key. Without `Retry-After` the same key is not run again: read the state, and
only if the change did not happen send it with a new key.

## The HTTP answer

A call answers the model, not the HTTP response. To read how the API answered (the status, the headers such as the rate limit, the request id to quote when you ask for help, and whether a repeated write was answered from its saved result by its `Idempotency-Key`), pass `onResponse` to the `Client` for every call, or in the `RequestOptions` of one call. It is called with every answer received, a success or not, and the request. What it throws after a write is raised as an `ApiErrorException` with the idempotency key and the outcome of the write (yours is `getPrevious()`, except after a webhook rotation or a streaming session, whose message only names its class):

```php
$client = new Client(onResponse: fn ($response) => $log->info($response->getHeaderLine('Idempotent-Replayed')));
```

The response is a PSR-7 `ResponseInterface`: read `X-Request-Id`, `RateLimit-*` or `Idempotent-Replayed` with `getHeaderLine()`. The callback of the client runs before the one of the call.

A call that fails gives you an error that carries the status, the headers and the request id (see Errors).

## Decimals

Money, quantities and prices are decimal strings on the wire and stay strings in every answer, so no digit is rounded or lost (`"190.45"`). The API takes a plain decimal in a request: digits, an optional minus sign and a fraction, no exponent. A request takes the string with the exact digits (`'0.30000000000000004'`). Anything but a plain decimal such as `1e3` or `1,5` is refused, in the constructor and in a setter. In a file with `declare(strict_types=1)` a float or an integer is a `TypeError`; without it PHP turns the number into a string before the SDK sees it (`0.1 + 0.2` becomes `'0.3'`), so pass strings.

Do not build an amount from a binary float: `0.1 + 0.2` is not `0.3`.

## Streaming

Streaming gives you real-time **quotes, orders and positions** over WebSockets, as typed messages. It speaks the protocol of the
[streaming guide](https://docs.traderspost.io/docs/developer-resources/public-api-streaming), and a stream only reads: it never places,
changes or cancels an order. Decimals are strings, as everywhere in the SDK.

The API has two endpoints, one for market data and one for trading, and the token needs the scope of each one you use:

| Endpoint | Carries | Scope |
|---|---|---|
| market | `quotes` | `stream:market` |
| trading | `orders` and `positions` | `stream:trading` |

A **session** (`POST /v1/streaming/sessions`) lists the endpoints your token may use with one single-use **ticket** for each, the
`accounts` it can carry (with the `channels` each may receive) and the `limits` of your plan. The SDK opens a session for every connection,
connects each socket with its ticket, subscribes, and opens only the sockets your subscriptions need: quotes use the market endpoint,
orders and positions the trading endpoint. A plan allows a few connections for each endpoint (the `limits` of the session say how many), and
a newer connection beyond that closes the oldest with `4409`.

Messages arrive as typed objects in a plain `foreach`. The WebSocket package is optional, so a project that only calls the REST API does not install it:

```bash
composer require amphp/websocket-client
```

Quotes, on the market endpoint:

```php
<?php

// Needs the WebSocket package: composer require amphp/websocket-client
// Run it from the command line (php examples/stream-quotes.php), not under PHP-FPM.

require __DIR__ . '/../vendor/autoload.php';

use Amp\DeferredCancellation;
use Revolt\EventLoop;
use TradersPost\Client;
use TradersPost\Streaming\Message\Quote;
use TradersPost\Streaming\Message\Reconnecting;
use TradersPost\Streaming\Stream;
use TradersPost\Streaming\StreamException;
use TradersPost\Streaming\Subscription;

// The token comes from the environment variable TRADERSPOST_TOKEN, like every call of the client.
$client = new Client();

$stream = Stream::open($client, [Subscription::quotes(['AAPL', 'BTC-USD'], minIntervalMs: 250)]);

// Ctrl+C ends the loop cleanly and closes the socket.
$cancel = new DeferredCancellation();
EventLoop::onSignal(SIGINT, static fn () => $cancel->cancel());

try {
    foreach ($stream->messages($cancel->getCancellation()) as $message) {
        match (true) {
            $message instanceof Quote => printf("%s bid %s ask %s\n", $message->symbol(), $message->bid(), $message->ask()),
            // Not connected: the session could not be opened or the socket ended. The next try is in delay() seconds.
            $message instanceof Reconnecting => printf("reconnecting in %.1f s\n", $message->delay()),
            default => null,
        };
    }
} catch (StreamException $e) {
    // The endpoint cannot be reconnected (access removed, a token without the scope ...): $e->reason says why.
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
```

Orders and positions, on the trading endpoint, with the snapshots that follow a reconnect:

```php
<?php

// Needs the WebSocket package: composer require amphp/websocket-client
// Run it from the command line (php examples/stream-orders.php), not under PHP-FPM.

require __DIR__ . '/../vendor/autoload.php';

use Amp\DeferredCancellation;
use Revolt\EventLoop;
use TradersPost\Client;
use TradersPost\Streaming\Message\OrderEvent;
use TradersPost\Streaming\Message\PositionEvent;
use TradersPost\Streaming\Message\Reconnected;
use TradersPost\Streaming\Message\Snapshot;
use TradersPost\Streaming\Stream;
use TradersPost\Streaming\StreamException;
use TradersPost\Streaming\Subscription;

$client = new Client();

// Orders and positions of every account the token can read.
$stream = Stream::open($client, [Subscription::trade()]);

// Ctrl+C ends the loop cleanly and closes the socket.
$cancel = new DeferredCancellation();
EventLoop::onSignal(SIGINT, static fn () => $cancel->cancel());

try {
    foreach ($stream->messages($cancel->getCancellation()) as $message) {
        match (true) {
            $message instanceof Snapshot => printf("snapshot of %s: %d items\n", $message->stream(), count($message->items())),
            $message instanceof OrderEvent => printf("order %s: %s\n", $message->orderId() ?? '?', $message->event()),
            $message instanceof PositionEvent => printf("position %s: %s\n", $message->toPosition()?->symbol ?? '?', $message->closed() ? 'closed' : 'changed'),
            // The connection was replaced: what you hold may be stale until the snapshots that follow arrive.
            $message instanceof Reconnected => printf("%s reconnected\n", $message->endpoint->value),
            default => null,
        };
    }
} catch (StreamException $e) {
    // The endpoint cannot be reconnected (access removed, replaced by a newer connection ...): $e->reason says why.
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
```

A `Stream` runs on the [Revolt](https://revolt.run) event loop (amphp), so it is for scripts and workers run from the command line, not
for PHP-FPM or other request-per-process runtimes. Without the package, `Stream::open()` throws a `StreamingDependencyException` that
says `composer require amphp/websocket-client`.

Messages are `Hello`, `Subscribed`, `Quote`, `OrderEvent`, `PositionEvent`, `Snapshot`, `AccountStatus`, `SourceStatus`, `AccessChanged`, `Goodbye`, `ErrorMessage`, `Connecting`, `Connected`, `Reconnecting`, `Closed`, `Reconnected` (these five are made by the SDK) and `Unknown`. A message type or field the SDK does not know never ends a stream: it is an `Unknown`, or just in `$message->raw`. Decimals stay strings, as in the REST API.

### Subscriptions

A subscription names what to watch:

- `quotes` take `symbols`, and optionally `minIntervalMs`: at most one quote of a symbol in that many milliseconds (the latest one).
- `orders` and `positions` take the `accounts` to follow, and can be narrowed by asset class and, for orders, by event.
- `accounts` is `"all"` (the default, accounts added later included) or a list of connection account ids.
- `sources` are TradersPost's own market data feeds (`massive`, `traderspost`: the `hello` lists them) for `quotes`. They are not accounts,
  they need no account at all, and naming only `sources` leaves `accounts` out.

Every subscription is sent again after each reconnect, so you subscribe once. A subscription over the limits of your plan is refused.

The gateway limits how fast commands may arrive, so the SDK paces what it sends: more than 15 subscriptions take a moment to start (100
take about 11 seconds), and so they do again after a reconnect. Those already accepted deliver meanwhile.

`Subscription::quotes()`, `orders()`, `positions()` and `trade()` (both) take the accounts, symbols and filters of the subscription, for example `Subscription::quotes(['AAPL', 'MSFT'], minIntervalMs: 250)`.

Change what you follow while it runs: `$id = $stream->subscribe(Subscription::quotes(['TSLA']))` sends the subscription on the live socket (and connects its endpoint if the stream is not on it), repeats it after every reconnect and answers its request id. `$stream->unsubscribe($id)` ends it; the ones you opened the stream with are `s1`, `s2` ... in their order. When the session has no address for the endpoint a `subscribe` added (a token without `stream:trading`, or only TradersPost Paper accounts), an `ErrorMessage` with the code `no_endpoint` carries its request id and the rest of the stream goes on; with nothing else subscribed, the stream ends with a `StreamException` (`StopReason::NoScope`). Call both from inside your `foreach` or another callback of the event loop. A stream that has ended refuses `subscribe` with a `LogicException`: build another.

### TradersPost Paper accounts

A TradersPost Paper account is an account like any other, and it **streams quotes only**: its `channels` are `["quotes"]`, there is no
orders or positions stream for it, and naming it for them is refused by the gateway with `insufficient_scope`. A token whose only streamable
account is a Paper account (with `stream:market`) therefore gets a **market-only session**: the market endpoint, no trading endpoint. Its
quotes arrive tagged with the Paper account's id, for `accounts` `"all"` or for its id. `sources` stay available to name TradersPost's own
feeds. For orders and positions, stream a broker account that carries them (a broker's own paper account works), or poll the REST API
for the Paper account.

A subscription to orders or positions on a session with no trading endpoint (the token lacks `stream:trading`, or none of its accounts
carries orders and positions) is never retried: the stream ends at once, without connecting, with an error that says the session has no
trading endpoint. A token with only `stream:trading` and no account that streams orders or positions has no session at all: the API
answers `422` `no_streamable_accounts`.

A Paper account is listed in `Hello::accounts()` with `channels` `["quotes"]` only (`broker_slug` `traderspost`), and its quotes arrive tagged with its `connection_account_id` (`Quote::source()`), for `accounts: 'all'` or the account named by its id. A token with no connection at all gets a market-only session too, with `accounts` empty. TradersPost's own feeds stay available by name: `Hello::sources()` lists them (`massive`, `traderspost`), and `Subscription::quotes(['AAPL'], sources: ['massive'])` reads one (a subscription that names only `sources` sends no `accounts`; add `accounts: 'all'` to read both). `Subscribed::sources()` lists each feed with its `state`, `Quote::source()` says where a quote came from, and `SourceStatus` tells when a feed is down.

A stream that subscribes to `orders()`, `positions()` or `trade()` on a session with no trading endpoint ends with a `StreamException` (`StopReason::NoScope`, endpoint `trading`, "The session has no trading endpoint ...") instead of waiting. A token with only `stream:trading` and nothing that streams orders or positions gets no session: `422` `no_streamable_accounts`, as a `ValidationException`. Poll the REST orders and positions for a Paper account.

### Staying connected

You read messages; the stream does the rest, for each socket on its own:

- **A new session for every connection**, because a ticket works once. It connects with the subprotocol `traderspost.v1` and the ticket,
  waits for `hello`, and subscribes. The market and the trading socket that connect together share one session request (it holds a ticket
  for each endpoint); a reconnect always opens a session of its own.
- **It notices a dead connection**: a `ping` every 20 seconds, and 60 seconds with nothing received end the socket and reconnect.
- **It renews the session** (about 15 minutes long) with `reauthorize` three minutes before it ends, using a new session's ticket, without
  dropping the socket. A renewal whose session call fails keeps the socket: it is asked again after 30 seconds, then after twice as long each time, up to every 5 minutes (or after what `Retry-After` asks, an hour at most). One that is refused for good (a `4xx` other than `408` and `429`) is not asked again: the socket ends with its session and the reconnect opens the next.
- **It reconnects with a back-off**: before attempt `n` it waits `min(30 s, 1 s * 2^n)` plus up to a second of jitter, and starts again
  from the first wait only after a connection stayed up for 30 seconds. It never waits less than one second, even after a clean
  close, a `goodbye` of 0 ms or a `Retry-After` of 0, so a server that closes at once cannot make a tight loop. `goodbye.reconnect_after_ms`
  (with jitter) and the `Retry-After` of a refused session or handshake (seconds or a date, honored in full up to an hour) can only make the
  wait longer. Closing the stream ends a wait at once.
- **It tells you what it does**: every SDK reports a reconnect in its own messages, so a stream that cannot connect is never silent.

Delivery is at most once and there is no replay. After every reconnect the trading stream begins with new **snapshots** of orders and
positions: replace what you hold with a snapshot, do not merge it (a large state arrives in chunks that share a `seq`). Quotes have no
snapshots: the next quote replaces the last. Each order and position event carries a `seq` that rises by one for each account and stream,
so a `seq` that skips means you missed something: ask for new snapshots.

Connection state arrives as messages too, made by the SDK (all extend `StateMessage`): `Connecting(attempt)` before every try, `Connected(connection)` once the server said `hello`, `Closed(code)` when a connected socket ends, and `Reconnecting(attempt, delay, closeCode, reason)` before every wait (its `error()` is what was thrown when the session or the connection could not be opened, a failing token provider's own exception being its `getPrevious()`), **including when the session could not be opened** (a 503, a refused connection), so a stream that cannot connect is never silent. `attempt` counts from 1 and starts again after a connection that stayed up. After a reconnect you get a `Reconnected`, then the new snapshots: replace what you hold. A stream on both endpoints shares the session of its first two connections, so it opens one. A session is renewed at most once a second.

The session calls (at each connection and renewal) go through amphp/http-client, so they never block the loop: pings, the silence watchdog and the other endpoint keep running while one is pending. They send your `Client`'s token, base URL and User-Agent, and follow the same exceptions. A failed session call is not retried by the call: the stream's own back-off opens the next session, under a new `Idempotency-Key`. A `Client` built with your own PSR-18 `httpClient` is not used for them: for a proxy or a private CA pass an `Amp\Http\Client\HttpClient` as the `httpClient` argument of `Stream::open()` (see below).

After `access.changed` the stream goes on with the accounts that are left, and an account that comes back must be subscribed again.

### Close codes and refusals

| Close | Means | The stream |
|---|---|---|
| `4403` | access removed (a revoked token, a lost scope) | stops with an error, no retry |
| `4400` | protocol error | stops with an error, no retry |
| `4410` | idle: nothing subscribed, or no ping answered | reconnects while you have a subscription there; otherwise ends that endpoint (a new subscribe opens it again, unless it was the last one and the stream has ended) |
| `4409` | a newer connection of yours replaced this one | stops with an error (both endpoints, when one stream carries both), unless you ask to reconnect: two programs that share a token would otherwise replace each other for ever |
| any other (`1006`, `4401`, `4408`, `4429`, `4500`, `4503`, `4509`...) | the connection ended | reconnects with the back-off, new session |

A session the API refuses with any 4xx but 408 and 429 (a revoked token, a missing scope, streaming not enabled, no streamable account),
and a WebSocket handshake refused with such a 4xx, end the stream with that error: asking again gets the same answer. A 429, a 5xx, a
refused connection and a lost one are waited out and tried again. The one exception is a handshake refused with `401` (an expired or used
ticket): it gets one more try with a fresh session, a second `401` in a row ends the stream, and a connection that reached `hello` gives the
retry back.

A subscription the server refuses (an `error` in answer to a subscribe) ends the stream with that error when it leaves nothing to watch: no
accepted and no pending subscription. While another subscription is live, the refusal arrives as a message and the stream goes on. Either way the
error says which subscription was refused.

Close code 4410 (idle) reconnects an endpoint that has a subscription; one with none left (all refused or ended) ends, and a new `subscribe()` connects it again while the other endpoint keeps the stream running. When it was the last one the stream has ended: build another. 4403 (access removed), 4400 (protocol error) and 4409 (replaced by a newer connection) throw a `StreamException` with the `reason`, after the messages already read; `new StreamOptions(reconnectOnReplaced: true)` reconnects after 4409 instead. A session that cannot be opened for good (bad token, no scope, streaming not enabled) throws the `TradersPostException`. A subscription the server refuses is an `ErrorMessage` while another one is accepted or waiting for its answer; when none is left, the stream throws a `StreamException` with `StopReason::SubscriptionRefused` and the `requestId` of the refused one (`s1`), after that message. A WebSocket upgrade refused with a 4xx other than 408 and 429 throws a `StreamException` with `StopReason::Refused`.

### Slow readers

Quotes are conflated by design: you get the latest quote of a symbol, not every tick (ticks of one symbol within about 16 ms arrive as the
latest, and `minIntervalMs` paces them further). Between the socket and your code there is a bounded queue of 1000 messages.
Orders, positions and snapshots are never dropped silently. A reader that stays far behind is handled by the server, which sends only the latest quote
of each symbol and, at a backlog of about 2 MiB, closes the socket with `4509`; the stream reconnects and the snapshots bring you up to date.

The queue (`StreamOptions::$queueSize`, 1000) is bounded. A loop that cannot keep up stops the socket being read; the server then cuts the connection (4509) and the stream reconnects with fresh snapshots. While the stream runs, nothing is dropped without a `Reconnected`; `stop()` drops what is still queued (see Closing).

### Closing

Close the stream when you are done: it closes the sockets, ends every wait and releases its tasks or threads. Closing it twice
is safe. The SDK never writes a ticket or a token to an error message, a message or a log.

`$stream->stop()` or the `Cancellation` you pass to `messages()` ends the loop, closes the sockets and interrupts any back-off at once. The loop ends after the message in hand: messages still in the queue (up to `queueSize`) are dropped, order updates included, so read the state again if you need it.

### Messages

| Class | `type` | Read with |
|---|---|---|
| `Hello` | `hello` | `sessionId()`, `expiresAt()`, `accounts()`, `sources()` |
| `Subscribed` | `subscribed` | `requestId()` (`s1`, `s2` ... in the order you made your subscriptions), `subscriptionId()`, `sources()`, `rejectedSymbols()` |
| `Quote` | `quote` | `symbol()`, `bid()`, `ask()`, `last()`, `mark()`, `status()` (strings), `source()`, `data()` |
| `OrderEvent` | `order` | `event()`, `orderId()`, `toOrder()` (a `TradersPost\Model\Order`), `order()` (the frame's array), `fill()`, `seq()`, `connectionAccountId()`, `mode()`, `brokerSlug()` |
| `PositionEvent` | `position` | `toPosition()` (a `PositionChange`: `symbol`, `side`, `quantity`, `closed`, `averageEntryPrice`, null when the broker does not say), `position()` (the frame's `data` array), `closed()`, `seq()` and the account accessors |
| `Snapshot` | `snapshot` | `stream()`, `reason()`, `asOf()`, `part()` and `parts()`, `orders()` or `positions()` (models), `items()` (the frames' arrays) |
| `AccountStatus`, `SourceStatus` | `account.status`, `source.status` | `state()` (raw string) and `knownState()` (a `StreamState`, null for a state the SDK does not know), `reason()` |
| `AccessChanged` | `access.changed` | `grantVersion()` |
| `Goodbye` | `goodbye` | `reason()`, `reconnectAfterMs()` |
| `ErrorMessage` | `error` | `code()`, `message()`, `requestId()` |
| `Connecting` | made by the SDK (`client.connecting`) | `attempt()` |
| `Connected` | made by the SDK (`client.connected`) | `connection()` |
| `Reconnecting` | made by the SDK (`client.reconnecting`) | `attempt()`, `delay()` (seconds), `closeCode()`, `reason()` |
| `Closed` | made by the SDK (`client.closed`) | `code()` |
| `Reconnected` | made by the SDK | `connection()`, `previousCloseCode()` |
| `Unknown` | any other type | `$message->raw` |

The frames of the [streaming guide](https://docs.traderspost.io/docs/developer-resources/public-api-streaming#example-frames) arrive as these objects: an `order` frame is an `OrderEvent` whose `toOrder()` is the `Order` model that `orders()->get()` returns (its `getStatus()` is an `OrderStatus`, `UNRECOGNIZED` for a status this version does not know), a `position` frame is a `PositionEvent` whose `toPosition()` is a `PositionChange` (the position after the change, `closed` true when it is gone; not a full `Position`: it has no profit or loss and its entry price may be null), and a `snapshot` frame is a `Snapshot` whose `orders()` or `positions()` are lists of `Order` and `Position` models.

```php
if ($message instanceof OrderEvent) {
    $order = $message->toOrder();                 // TradersPost\Model\Order
    printf("%s %s %s of %s\n", $order->getSymbol(), $order->getStatus()?->value, $order->getFilledQuantity(), $order->getQuantity());
} elseif ($message instanceof PositionEvent) {
    $change = $message->toPosition();             // TradersPost\Streaming\Message\PositionChange
    printf("%s %s %s%s\n", $change->symbol, $change->side->value, $change->quantity, $change->closed ? ' (closed)' : '');
} elseif ($message instanceof Snapshot) {
    $held = $message->stream() === 'orders' ? $message->orders() : $message->positions(); // replace what you hold with these
}
```

A `Quote` holds what the broker sent in that message: any of `bid()`, `ask()`, `last()` and `mark()` can be `null`, also after an earlier
quote of the symbol had it. Keep the last value you saw of each if you show all of them.

Every message has `$endpoint` (`Endpoint::Market` or `Endpoint::Trading`), `$raw` (the decoded JSON), `type()` and `ts()`. `pong` and `reauthorized` are the stream's own and are not delivered.

### Options and other WebSocket libraries

`new StreamOptions(...)` sets `queueSize`, `pingInterval`, `silenceTimeout`, `renewLead`, `stableAfter`, `reconnectOnReplaced`, `gatewayUrl` and `maxAttempts` (after that many failed connects in a row the stream throws `StopReason::GaveUp`; the default is to keep trying). The defaults are the ones of the streaming guide: change them only in a test.

The WebSocket library has no subprotocol option, so the subprotocol goes in the `Sec-WebSocket-Protocol` header with the ticket in `Authorization: Bearer`. TLS verifies the server against the system CA bundle, and nothing turns that off: for a private CA or a proxy, give `Stream::open()` an `Amp\Http\Client\HttpClient` as `httpClient` (below), or build your own `Amp\Websocket\Client\WebsocketConnector` and pass `new AmpConnector($yourConnector)` as the `connector`.

`Connector` and `Connection` are small interfaces: implement them to use another WebSocket library or an in-memory fake, and give `Stream` a `Clock` to replace the wait of a back-off with a virtual one. The SDK's own tests do both.

### Gateway host, private CA and amphp

- **Another gateway host** (a local or staging gateway, a proxy): `new StreamOptions(gatewayUrl: 'https://gateway.internal:8443')` makes
  every socket connect there: the scheme, host and port of the address the session names are replaced by the gateway's, and a path on
  the gateway (a proxy at `/tp`) is kept as a prefix in front of the path the session names. The REST calls still go to the client's `baseUrl`.
- **A private CA**: `new Client(caFile: '/etc/ssl/internal-ca.pem')` covers the REST calls of the default client, the session calls of a
  `Stream` and its WebSocket sockets, and `new OAuth(caFile: ...)` the sign-in. With a HTTP client of your own, give the CA to the three
  places that make a TLS connection yourself:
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
    ->followRedirects(0)
    ->retry(0)
    ->usingPool(new UnlimitedConnectionPool(new DefaultConnectionFactory(connectContext: (new ConnectContext())->withTlsContext($tls))))
    ->build();

$stream = Stream::open($client, [Subscription::trade()], httpClient: $amp);
```

- **A client on amphp or ReactPHP-style fibers.** The default HTTP client of the SDK is Guzzle, which blocks the event loop for the
  length of a call. On amphp pass amphp's own client, through the PSR-18 adapter (`composer require amphp/http-client-psr7`), and wait
  with `Amp\delay` where you wait to repeat a call, so that does not block the loop either. amphp's client follows redirects and
  retries unless told not to, and these calls hold your token and orders, so turn both off:

```php
use Amp\Http\Client\Psr7\PsrAdapter;
use Amp\Http\Client\Psr7\PsrHttpClient;
use Amp\Http\Client\HttpClientBuilder;
use GuzzleHttp\Psr7\HttpFactory;

$amp = (new HttpClientBuilder())->followRedirects(0)->retry(0)->build();
$client = new Client(
    httpClient: new PsrHttpClient($amp, new PsrAdapter(new HttpFactory(), new HttpFactory())),
);
```

  Call the client from inside a fiber (`Amp\async()`, or the main script of a loop run by Revolt). `tests/AmpClientTest.php` runs this.
- **Which exceptions say a write was not sent.** `isRetryable()` of a `ConnectionException` is true for a write only when the default client threw Guzzle's
  `GuzzleHttp\Exception\ConnectException` or `RequestException` with a curl error that says nothing was sent (connection refused,
  unresolved host, a TLS handshake that failed, a certificate that cannot be verified, a connect timeout) and curl's figures prove that no connection of the call carried the request: it sends a request again when the
  connection it reused dies unanswered, and such a write stays unknown even when the second connection is refused. With a libcurl whose
  figures cannot tell (some report no request size), the write is unknown. A client you give cannot say that, a Guzzle client of yours
  and amphp's included (it may retry, and reports its last attempt alone), so for its failed write `isRetryable()` is false: read the state of the order, or send it again with the same `idempotencyKey`, which is safe whatever happened.
  The SDK repeats nothing either way.

## Testing your code

Code that uses the SDK is tested without a network, at one of two levels:

- **Put a double in place of the client**, or of the one group of calls your code uses, and the test decides what each call answers.
- **Keep the real client and replace its transport**: inject a PSR-18 client that answers what you script (`new Client('test-token', httpClient: $stub)`). The SDK's own code (decoding, errors, `retryable`, `outcome_unknown`) then
  runs against the answers you script, and nothing leaves the process.

Whichever you use, a good test double never reaches the network (a test needs no real token: any non-empty string builds a client); answers the
calls the test scripted and fails on any other, so a test never reaches the network by accident; and can answer a call with a failure built the way the
SDK builds one (a status, a code, `retry after`, the `retryable` and `outcome_unknown` advice), so the code that handles a failure is tested too. The SDK never retries, so a scripted failure is one call: a test of your own retry counts the calls itself.

Type against `TradersPost\ClientInterface` and the resource interfaces and mock them. Neither needs a server.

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

To test the SDK's own behavior (errors, `retryAfter`) with your code, give the real client the PSR-18 stub; the SDK's
[`tests/StubHttpClient.php`](tests/StubHttpClient.php) is a ten-line example. To test against the real API, use a TradersPost Paper account and a token made with the **Paper trading** preset.

## Safe trading

- **Preview a write before you send it.** An operation that can be previewed has a `preview` twin that changes nothing and answers
  what the write would do (`previewCreate()` next to `create()`); see [Dry runs](#dry-runs).
- **Send your own idempotency key on every order you may repeat.** Every write carries an `Idempotency-Key`: a random one the client
  makes, or yours (`idempotencyKey: 'signal-4711'` as a named argument, or in `RequestOptions`). The same key and the same request answer the first result and place nothing
  twice (the API keeps a key for 24 hours), so a program that restarts after an unknown outcome repeats the order with the key it
  used. A new call with a new key is a new order.
- **Decimal amounts (quantities, prices) are strings**, so nothing is rounded on the way; see [Decimals](#decimals).
- **Errors are `application/problem+json`** (RFC 9457) with a stable `code` (`$e->problemCode`): switch on it, never on
  the message.
- **Do not log webhook URLs or stream tickets.** The object you ask for holds the real value, and what your program logs is up to
  it. Anyone with a webhook URL can send signals to the strategy.
- **The SDK never retries a call.** It sends each call once; the `retryable` and `outcome_unknown` flags of an error are advice for you to act
  on, spelled as the language does (see [Retries and idempotency](#retries-and-idempotency)).

## Versioning

The SDK follows [semantic versioning](https://semver.org): a patch release never changes the API. While it is in preview (`0.x`) a
minor version may change the API, so pin the minor version you use; every release is listed in the releases of the repository.

The API it talks to is versioned in the path (`/v1`), and a new version of this SDK never changes what `/v1` does. `/v1` changes only
in ways that keep working code working: a new member in an answer and a new value of an enumeration are not breaking changes, so the SDK
reads them instead of failing.

The models ignore a member they do not know. An enum value they do not know is the enum's `UNRECOGNIZED` case, and `$model->rawValue()` keeps the text the API sent, which is also what is sent back if you send the model again.

`TradersPost\Client::VERSION` is the version of the SDK, as the User-Agent says.

## Documentation

- [API reference and guides](https://docs.traderspost.io)
- [The `tp` command line](https://github.com/TradersPost/traderspost-cli), for the same API from a terminal

## Licence

Licensed under the [Apache License 2.0](LICENSE).

## About this repository

Most of it is generated by a pinned OpenAPI Generator from the API description and is rewritten on every sync: do not edit
generated files by hand, because a sync replaces them. It is kept in step with the API by pull requests from the TradersPost
team. Report a problem with this SDK by [opening an issue](../../issues); for the API or your account, contact TradersPost support. Security problems: see [SECURITY.md](SECURITY.md).
