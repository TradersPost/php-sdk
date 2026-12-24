<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use TradersPost\Internal\TokenSource;

/** What the client knows that opening a streaming session needs: the same base URL, token, User-Agent and private CA as its own calls. @internal */
final class SessionSettings
{
    public readonly TokenSource $tokens;

    public function __construct(
        #[\SensitiveParameter] public readonly string $baseUrl,
        #[\SensitiveParameter]
        TokenSource|string $token,
        public readonly string $userAgent,
        #[\SensitiveParameter] public readonly ?string $gatewayUrl = null,
        public readonly ?string $caFile = null,
    ) {
        $this->tokens = is_string($token) ? TokenSource::fixed($token) : $token;
    }
}
