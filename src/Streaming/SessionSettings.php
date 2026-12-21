<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

/** What the client knows that opening a streaming session needs: the same base URL, token, and User-Agent as its own calls. @internal */
final class SessionSettings
{
    public function __construct(
        public readonly string $baseUrl,
        public readonly string $token,
        public readonly string $userAgent,
        public readonly ?string $gatewayUrl = null,
    ) {
    }
}
