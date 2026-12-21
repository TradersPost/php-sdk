<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use InvalidArgumentException;

/**
 * What to receive. Quotes are on the market endpoint, orders and positions on the trading endpoint; a stream opens the endpoints of the
 * subscriptions you give it and sends them again after every reconnect.
 */
final class Subscription
{
    /** @param array<string, mixed> $command */
    private function __construct(public readonly Endpoint $endpoint, private readonly array $command)
    {
    }

    /**
     * @param list<string>                                      $symbols       as the REST routes spell them (`AAPL`, `BTC-USD`, `ESZ2026`)
     * @param ?int                                              $minIntervalMs at most one quote per symbol in that many milliseconds (0 to 60000)
     * @param 'all'|list<string|array<string, string>>|null     $accounts      `all`, connection account ids, or `['connection_account_id' => ..., 'mode' => 'paper']`; left out (null) it is `all`, unless you name `$sources`, when no account is read
     * @param list<string>                                      $sources       TradersPost's own market data feeds, as `hello.sources` lists them (`massive`, `traderspost`); they are named feeds, not accounts
     *                                                                         (a TradersPost Paper account streams quotes without naming one). Name `accounts: 'all'` as well to read your accounts' quotes too.
     */
    public static function quotes(array $symbols, ?int $minIntervalMs = null, string|array|null $accounts = null, array $sources = []): self
    {
        if ($symbols === []) {
            throw new InvalidArgumentException('Name at least one symbol.');
        }

        $command = ['op' => 'subscribe', 'channels' => ['quotes'], 'symbols' => $symbols];

        if ($accounts !== null || $sources === []) {
            $command['accounts'] = $accounts ?? 'all';
        }

        if ($minIntervalMs !== null) {
            $command['min_interval_ms'] = $minIntervalMs;
        }

        if ($sources !== []) {
            $command['sources'] = $sources;
        }

        return new self(Endpoint::Market, $command);
    }

    /**
     * @param 'all'|list<string|array<string, string>> $accounts
     * @param list<string>|null                        $assetClasses narrow to some asset classes
     * @param list<string>|null                        $events       narrow the orders to some order events (`filled`, `canceled` ...)
     */
    public static function orders(string|array $accounts = 'all', ?array $assetClasses = null, ?array $events = null): self
    {
        return self::trading(['orders'], $accounts, $assetClasses, $events);
    }

    /**
     * @param 'all'|list<string|array<string, string>> $accounts
     * @param list<string>|null                        $assetClasses
     */
    public static function positions(string|array $accounts = 'all', ?array $assetClasses = null): self
    {
        return self::trading(['positions'], $accounts, $assetClasses, null);
    }

    /**
     * Orders and positions in one subscription.
     *
     * @param 'all'|list<string|array<string, string>> $accounts
     * @param list<string>|null                        $assetClasses
     */
    public static function trade(string|array $accounts = 'all', ?array $assetClasses = null): self
    {
        return self::trading(['orders', 'positions'], $accounts, $assetClasses, null);
    }

    /**
     * The `subscribe` command to send once `hello` has arrived.
     *
     * @return array<string, mixed>
     */
    public function command(string $id): array
    {
        return ['id' => $id] + $this->command;
    }

    /**
     * @param list<string>                             $channels
     * @param 'all'|list<string|array<string, string>> $accounts
     * @param list<string>|null                        $assetClasses
     * @param list<string>|null                        $events
     */
    private static function trading(array $channels, string|array $accounts, ?array $assetClasses, ?array $events): self
    {
        $command = ['op' => 'subscribe', 'channels' => $channels, 'accounts' => $accounts];

        if ($assetClasses !== null) {
            $command['asset_classes'] = $assetClasses;
        }

        if ($events !== null) {
            $command['events'] = $events;
        }

        return new self(Endpoint::Trading, $command);
    }
}
