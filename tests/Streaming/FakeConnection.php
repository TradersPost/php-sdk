<?php

declare(strict_types=1);

namespace TradersPost\Tests\Streaming;

use Amp\Cancellation;
use Amp\Pipeline\ConcurrentIterator;
use Amp\Pipeline\Queue;
use TradersPost\Streaming\Connection;

/** An in-memory socket: the test plays the server with `serverSend()` and `serverClose()`, and reads what the client sent in `$sent`. */
final class FakeConnection implements Connection
{
    /** @var list<array<string, mixed>> the commands the client sent, decoded */
    public array $sent = [];

    /** @var (\Closure(array<string, mixed>, FakeConnection): void)|null the server's reaction to each command */
    public ?\Closure $onCommand = null;

    /** @var (\Closure(): void)|null what happens while the client closes the socket: a real close waits for the server */
    public ?\Closure $onClose = null;

    private ?int $code = null;

    /** @var Queue<string> */
    private readonly Queue $incoming;

    /** @var ConcurrentIterator<string> */
    private readonly ConcurrentIterator $reader;

    public function __construct()
    {
        $this->incoming = new Queue();
        $this->reader = $this->incoming->iterate();
    }

    /** @param array<string, mixed> $message */
    public function serverSend(array $message): void
    {
        $this->serverSendText(json_encode($message, JSON_THROW_ON_ERROR));
    }

    public function serverSendText(string $text): void
    {
        if (!$this->incoming->isComplete()) {
            $this->incoming->pushAsync($text)->ignore();
        }
    }

    public function serverClose(int $code): void
    {
        $this->code ??= $code;

        if (!$this->incoming->isComplete()) {
            $this->incoming->complete();
        }
    }

    public function receive(?Cancellation $cancellation = null): ?string
    {
        return $this->reader->continue($cancellation) ? $this->reader->getValue() : null;
    }

    public function send(string $text): void
    {
        $command = json_decode($text, true);
        \assert(is_array($command));
        /** @var array<string, mixed> $command */
        $this->sent[] = $command;

        if ($this->onCommand !== null) {
            ($this->onCommand)($command, $this);
        }
    }

    public function close(int $code = 1000): void
    {
        if ($this->onClose !== null) {
            ($this->onClose)();
        }

        $this->serverClose($code);
    }

    public function isClosed(): bool
    {
        return $this->code !== null;
    }

    public function closeCode(): ?int
    {
        return $this->code;
    }

    /** @return list<string> the `op` of each command sent */
    public function ops(): array
    {
        return array_map(static fn (array $c): string => (string) ($c['op'] ?? ''), $this->sent);
    }
}
