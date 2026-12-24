<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use Amp\Cancellation;

/** One open WebSocket, as the stream needs it. The default is built on amphp/websocket-client; implement it to use another library or a fake. */
interface Connection
{
    /**
     * The next text frame, or null once the connection is closed (then `closeCode()` says how).
     *
     * @throws \Amp\CancelledException
     */
    public function receive(?Cancellation $cancellation = null): ?string;

    public function send(string $text): void;

    /** Close and wait for the closing handshake; closing twice is harmless. It must return promptly, since `stop()` waits for it. */
    public function close(int $code = 1000): void;

    public function isClosed(): bool;

    /** The close code the connection ended with (1006 when there was none), null while it is open. */
    public function closeCode(): ?int;
}
