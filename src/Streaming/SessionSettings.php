<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

/** What the client knows that opening a streaming session needs: the same base URL, token, User-Agent and retry count as its own calls. @internal */
final class SessionSettings
{
    public function __construct(
        public readonly string $baseUrl,
        public readonly string $token,
        public readonly string $userAgent,
        public readonly int $maxRetries,
    ) {
    }
}
