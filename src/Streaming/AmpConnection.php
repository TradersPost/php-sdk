<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use Amp\ByteStream\StreamException;
use Amp\Cancellation;
use Amp\Websocket\WebsocketClient;
use Amp\Websocket\WebsocketException;

/** @internal a `WebsocketClient` of amphp/websocket as a `Connection` */
final class AmpConnection implements Connection
{
    public function __construct(private readonly WebsocketClient $client)
    {
    }

    public function receive(?Cancellation $cancellation = null): ?string
    {
        try {
            while (($message = $this->client->receive($cancellation)) !== null) {
                if ($message->isText()) {
                    return $message->buffer($cancellation);
                }
            }
        } catch (WebsocketException | StreamException) {
            // dropped inside a message: the connection ended, as when it drops between two
        }

        return null;
    }

    public function send(#[\SensitiveParameter] string $text): void
    {
        try {
            $this->client->sendText($text);
        } catch (WebsocketException) {
            // closed under us: receive() ends and the loop reconnects
        }
    }

    public function close(int $code = 1000): void
    {
        if (!$this->client->isClosed()) {
            $this->client->close($code);
        }
    }

    public function isClosed(): bool
    {
        return $this->client->isClosed();
    }

    public function closeCode(): ?int
    {
        return $this->client->isClosed() ? $this->client->getCloseInfo()->getCode() : null;
    }
}
