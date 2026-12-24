<?php

declare(strict_types=1);

namespace TradersPost\OAuth;

use DateTimeImmutable;
use TradersPost\Internal\Hidden;

/**
 * What the token endpoint gives: store it, and use `$accessToken` as the token of the `Client`. Printing the object (`print_r`,
 * `var_dump`, string conversion, `json_encode`) never shows the tokens. To keep it between requests, store the access token, the refresh
 * token, `expiresAt` and `scopes` yourself and make it again with the constructor.
 *
 * @property-read string $accessToken
 * @property-read string|null $refreshToken
 */
final class TokenSet implements \JsonSerializable
{
    private readonly Hidden $access;
    private readonly ?Hidden $refresh;

    /**
     * @param string               $tokenType    what the server said, `Bearer` when it said nothing
     * @param string|null          $refreshToken renews the access token; it is replaced at each renewal, so store the new one; null when the grant has none
     * @param list<string>         $scopes       what the token may do, which can be less than was asked (the values of `Scope`)
     * @param DateTimeImmutable|null $expiresAt  when the access token stops working, from the time of the answer; null when the server did not say
     */
    public function __construct(
        #[\SensitiveParameter]
        string $accessToken,
        public readonly string $tokenType = 'Bearer',
        #[\SensitiveParameter]
        ?string $refreshToken = null,
        public readonly array $scopes = [],
        public readonly ?DateTimeImmutable $expiresAt = null,
    ) {
        $this->access = Hidden::of($accessToken);
        $this->refresh = $refreshToken === null ? null : Hidden::of($refreshToken);
    }

    /** The secret is read as a property, and is none: no dumper, array cast or `var_export` finds it. */
    public function __get(string $name): mixed
    {
        return match ($name) {
            'accessToken' => $this->access->reveal(),
            'refreshToken' => $this->refresh?->reveal(),
            default => throw new \Error('Undefined property: ' . self::class . '::$' . $name),
        };
    }

    public function __isset(string $name): bool
    {
        return $name === 'accessToken' || ($name === 'refreshToken' && $this->refresh !== null);
    }

    public function __set(string $name, #[\SensitiveParameter] mixed $value): void
    {
        throw new \Error('Cannot modify ' . self::class . '::$' . $name);
    }

    /**
     * Whether the access token has reached `$expiresAt`, or will within the margin: renew before a call, not after the 401. The margin
     * is compared with the seconds left, so a huge one (`PHP_INT_MAX`) cannot overflow the sum.
     */
    public function expired(int $marginSeconds = 0): bool
    {
        return $this->expiresAt !== null && $marginSeconds >= $this->expiresAt->getTimestamp() - time();
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['accessToken' => '***', 'tokenType' => $this->tokenType, 'refreshToken' => $this->refreshToken === null ? null : '***', 'scopes' => $this->scopes, 'expiresAt' => $this->expiresAt?->format(DATE_ATOM)];
    }

    public function __toString(): string
    {
        return sprintf('TokenSet{scopes: [%s], expiresAt: %s}', implode(' ', $this->scopes), $this->expiresAt === null ? 'unknown' : $this->expiresAt->format(DATE_ATOM));
    }

    /** @return array<string, mixed> everything but the tokens, which `json_encode()` never writes */
    public function jsonSerialize(): array
    {
        return ['tokenType' => $this->tokenType, 'scopes' => $this->scopes, 'expiresAt' => $this->expiresAt?->format(DATE_ATOM)];
    }

    /** @return never `serialize()` would write the tokens: store the fields you need and make the object again with the constructor */
    public function __serialize(): array
    {
        throw new \LogicException('A TokenSet is not serialized: it holds tokens. Store its fields and rebuild it with the constructor.');
    }
}
