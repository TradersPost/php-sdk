<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use TradersPost\Exception\InvalidArgumentException;

/**
 * What to receive. Quotes are on the market endpoint, orders and positions on the trading endpoint; a stream opens the endpoints of the
 * subscriptions you give it and sends them again after every reconnect.
 */
final class Subscription
{
    /** @param array<string, mixed> $command */
    private function __construct(public readonly Endpoint $endpoint, private readonly array $command)
    {
        // refused here: a command is written later, perhaps after others have waited their turn
        if (json_encode($command) === false) {
            throw new InvalidArgumentException('The subscription cannot be sent: ' . json_last_error_msg() . ' (every name in it must be UTF-8).');
        }
    }

    /**
     * @param list<string>                                      $symbols       as the REST routes spell them (`AAPL`, `BTC-USD`, `ESZ2026`)
     * @param ?int                                              $minIntervalMs at most one quote per symbol in that many milliseconds (0 to 60000)
     * @param 'all'|list<string|array<string, string>>|null     $accounts      `all`, connection account ids, or `['connection_account_id' => ..., 'mode' => 'paper']`; left out (null) it is `all`, unless you give `$sources`, when no account is read. A list is sent as it is but for ids, which are lower-cased, an empty one too, which the gateway refuses
     * @param list<string>|null                                 $sources       TradersPost's own market data feeds, as `hello.sources` lists them (`massive`, `traderspost`); they are named feeds, not accounts
     *                                                                         (a TradersPost Paper account streams quotes without naming one). Name `accounts: 'all'` as well to read your accounts' quotes too.
     */
    public static function quotes(array $symbols, ?int $minIntervalMs = null, string|array|null $accounts = null, ?array $sources = null): self
    {
        if ($symbols === []) {
            throw new InvalidArgumentException('Name at least one symbol.');
        }

        $command = ['op' => 'subscribe', 'channels' => ['quotes'], 'symbols' => $symbols];

        if ($accounts !== null || $sources === null) {
            $command['accounts'] = self::lowerCased($accounts ?? 'all');
        }

        if ($minIntervalMs !== null) {
            $command['min_interval_ms'] = $minIntervalMs;
        }

        if ($sources !== null) {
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
     * This subscription without the accounts that are gone: itself when it names none of them, and null when nothing is left to receive
     * (no account and no source). An empty list is never made, and the key is only left out when there are sources.
     *
     * @internal
     *
     * @param \Closure(string, ?string): bool $gone whether an entry is gone, by its connection account id and the mode it names, if any
     */
    public function withoutAccounts(\Closure $gone): ?self
    {
        $accounts = $this->command['accounts'] ?? null;

        if (!is_array($accounts)) {
            return $this;
        }

        $left = array_values(array_filter($accounts, static function (mixed $account) use ($gone): bool {
            $id = is_array($account) ? ($account['connection_account_id'] ?? null) : $account;
            $mode = is_array($account) ? ($account['mode'] ?? null) : null;

            return !is_string($id) || !$gone($id, is_string($mode) ? $mode : null);
        }));

        if (count($left) === count($accounts)) {
            return $this;
        }

        $command = $this->command;

        if ($left !== []) {
            $command['accounts'] = $left;
        } elseif (($command['sources'] ?? []) !== []) {
            unset($command['accounts']);
        } else {
            return null;
        }

        return new self($this->endpoint, $command);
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
        $command = ['op' => 'subscribe', 'channels' => $channels, 'accounts' => self::lowerCased($accounts)];

        if ($assetClasses !== null) {
            $command['asset_classes'] = $assetClasses;
        }

        if ($events !== null) {
            $command['events'] = $events;
        }

        return new self(Endpoint::Trading, $command);
    }

    /**
     * The API takes an account id in any case, but the gateway compares exactly and answers `not_found` to one in upper case.
     *
     * @param 'all'|list<string|array<string, string>> $accounts
     *
     * @return 'all'|list<string|array<string, string>>
     */
    private static function lowerCased(string|array $accounts): string|array
    {
        if (!is_array($accounts)) {
            return $accounts;
        }

        return array_map(static function (string|array $account): string|array {
            if (is_string($account)) {
                return strtolower($account);
            }

            if (isset($account['connection_account_id'])) {
                $account['connection_account_id'] = strtolower($account['connection_account_id']);
            }

            return $account;
        }, $accounts);
    }
}
