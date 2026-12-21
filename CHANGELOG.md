# Changelog

What changed in this SDK, newest first.

## Unreleased

### 2026-12-21 (API description e01f41e68979)

**Breaking changes**

- A plain 500 on a write that is not an order no longer has an unknown outcome: outcomeUnknown is now the same rule as in the other SDKs: a plain 500, or a 5xx other than 502, 503 and 504 that says outcome_unknown, on a write that is not an order or position write leaves it false; for the six order and position writes any 5xx and a 408 still make it true. A 429 and a read after a 502, 503 or 504 stay retryable whatever the body says.
- A preview sends no idempotency key and refuses one: A preview (dry run) changes nothing, so it no longer carries an Idempotency-Key header, and a RequestOptions with an idempotencyKey passed to a preview is refused with an InvalidArgumentException before anything is sent.
- The User-Agent header can no longer be set per call: Naming User-Agent in the headers of a call's RequestOptions is refused with an InvalidArgumentException, like Authorization, Content-Type, Accept and Idempotency-Key. Add to it with the userAgentSuffix option of the client.
- ValidationException is no longer a kind of BadRequestException: A 422 and a 400 are now separate exceptions, both direct kinds of ApiErrorException. Code that caught BadRequestException to also catch a 422 must catch ValidationException too.

**New**

- Install the SDK from its package registry: The README and the documentation now install the SDK from its registry (`pip install traderspost`, `npm install @traderspost/sdk`, `composer require traderspost/sdk`, `gem install traderspost`, `cargo add traderspost`, a Maven dependency on `io.traderspost:traderspost-sdk`, `dotnet add package TradersPost`, and `go get` for Go), instead of from a checkout of the repository.
- Five runnable examples: quickstart, dry run, other environment and two streams: The package ships examples/quickstart.php, dry-run-order.php, another-environment.php, stream-orders.php and stream-quotes.php (replacing streaming.php); each is checked by the package's tests and linted in CI.

**Fixed**

- The client builds a group of calls only when you use it, and quotes read faster: new Client() no longer loads all fourteen groups of calls: a process that uses two loads two, which makes startup and memory smaller. Reading the fields of a streamed Quote, and turning an order or position event into a model, no longer copy the frame.
- The description says a preview takes no Idempotency-Key: The description of the `dry_run` parameter and of the `Idempotency-Key` header now say that a preview changes nothing and reserves no key, so there is no key to send with it. The behaviour of the API and the SDK methods is unchanged.

### 2026-12-21 (API description 9b82f676c0e3)

**Breaking changes**

- Quotes naming only sources no longer ask for all accounts: Subscription::quotes with sources and no accounts argument used to send accounts all as well. It now sends the sources alone, as the other SDKs do. Pass accounts all to take both. Subscribed gains a sources method.

**New**

- TradersPost Paper accounts stream quotes: A TradersPost Paper account now streams quotes like any other account: it is listed in the session's accounts with the quotes channel, and its quotes arrive tagged with its id. With the market scope a session opens even when no account carries orders or positions, with only the market endpoint. Orders and positions still need a broker account that streams.

**Fixed**

- A missing trading endpoint is explained: Asking for orders or positions when the session has no trading endpoint now says why: the token lacks the trading scope or no account carries orders and positions. It used to blame only the scope.
- The READMEs match the code: The README of each SDK is corrected where it described something the code no longer does: supported versions, error classes, streaming helpers and links to the documentation.

