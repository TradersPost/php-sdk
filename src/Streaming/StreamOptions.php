<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use TradersPost\Exception\InvalidArgumentException;

/** How a stream behaves. The defaults are the streaming guide's; change them only in a test. */
final class StreamOptions
{
    /** @var \Closure(): float */
    public readonly \Closure $random;

    /**
     * @param int             $queueSize         messages held between the socket and your loop; when it is full the socket stops being read (TCP backpressure), and a consumer that stays behind is cut off by the server (close code 4509) and reconnected, with fresh snapshots
     * @param float           $pingInterval      seconds between the JSON `ping`s that tell a live connection from a dead one
     * @param float           $silenceTimeout    seconds with nothing received after which the connection is dead and is replaced
     * @param float           $renewLead         seconds before the session ends at which its ticket is renewed (`reauthorize`)
     * @param float           $stableAfter       seconds a connection must have stayed up for the back-off to start again from one second
     * @param bool            $reconnectOnReplaced reconnect after close code 4409 (a newer connection took this one's place) instead of throwing `StreamException`
     * @param int|null        $maxAttempts       give up (`StopReason::GaveUp`) after this many failed connects in a row; null never gives up
     * @param string|null     $gatewayUrl        where the WebSocket gateway is, when it is not where the session says (a local or staging gateway, a proxy): `wss://stream.example.test:8443` or `https://...`. Its scheme, host and port replace those of each endpoint URL the session returns, whose path is kept; null uses the URL as given
     * @param (\Closure(): float)|null $random   a number in [0, 1) for the jitter; `mt_rand` by default
     */
    public function __construct(
        public readonly int $queueSize = 1000,
        public readonly float $pingInterval = 20.0,
        public readonly float $silenceTimeout = 60.0,
        public readonly float $renewLead = 180.0,
        public readonly float $stableAfter = 30.0,
        public readonly bool $reconnectOnReplaced = false,
        public readonly ?int $maxAttempts = null,
        #[\SensitiveParameter] public readonly ?string $gatewayUrl = null,
        ?\Closure $random = null,
    ) {
        if ($queueSize < 1 || $pingInterval <= 0 || $silenceTimeout <= 0 || $renewLead < 0 || ($maxAttempts !== null && $maxAttempts < 1) || ($gatewayUrl !== null && self::parts($gatewayUrl) === null)) {
            throw new InvalidArgumentException('Stream options out of range.');
        }

        $this->random = $random ?? static fn (): float => mt_rand() / (mt_getrandmax() + 1);
    }

    /** Whether this can be a `gatewayUrl`. @internal */
    public static function isGatewayUrl(#[\SensitiveParameter] string $url): bool
    {
        return self::parts($url) !== null;
    }

    /** These options with the gateway a client was configured with, unless this already names one. */
    public function withDefaultGateway(#[\SensitiveParameter] ?string $gatewayUrl): self
    {
        if ($this->gatewayUrl !== null || $gatewayUrl === null) {
            return $this;
        }

        return new self($this->queueSize, $this->pingInterval, $this->silenceTimeout, $this->renewLead, $this->stableAfter, $this->reconnectOnReplaced, $this->maxAttempts, $gatewayUrl, $this->random);
    }

    /** The URL a socket connects to: the one the session gave, moved to the gateway when `gatewayUrl` is set. */
    public function endpointUrl(#[\SensitiveParameter] string $url): string
    {
        $gateway = $this->gatewayUrl === null ? null : self::parts($this->gatewayUrl);
        $given = parse_url($url);

        if ($gateway === null || $given === false) {
            return $url;
        }

        return $gateway['scheme'] . '://' . $gateway['host'] . ($gateway['port'] === null ? '' : ':' . $gateway['port'])
            . rtrim($gateway['path'], '/') . ($given['path'] ?? '/') . (isset($given['query']) ? '?' . $given['query'] : '');
    }

    /** @return array{scheme: string, host: string, port: ?int, path: string}|null */
    private static function parts(#[\SensitiveParameter] string $url): ?array
    {
        $parts = parse_url($url);
        $scheme = match (strtolower((string) ($parts['scheme'] ?? ''))) {
            'ws', 'http' => 'ws',
            'wss', 'https' => 'wss',
            default => null,
        };

        // a user name or password would be printed with the options and in errors
        if ($parts === false || $scheme === null || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return ['scheme' => $scheme, 'host' => $parts['host'], 'port' => $parts['port'] ?? null, 'path' => $parts['path'] ?? ''];
    }
}
