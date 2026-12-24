<?php

declare(strict_types=1);

namespace TradersPost\Tests\Streaming;

use Amp\DeferredCancellation;
use Amp\Future;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TradersPost\Model\StreamingSession;
use TradersPost\ObjectSerializer;
use TradersPost\Streaming\AmpConnector;
use TradersPost\Streaming\Stream;
use TradersPost\Streaming\StreamOptions;
use TradersPost\Streaming\Subscription;

use function Amp\async;
use function Amp\delay;

/** A reader slower than the gateway, and a gateway that never answers the close: ending the stream still ends it, and soon. */
final class StopUnderLoadTest extends TestCase
{
    use LoopGuards;

    protected function tearDown(): void
    {
        $this->cancelGuards();
    }

    /** @return iterable<string, array{bool}> */
    public static function ways(): iterable
    {
        yield 'stop()' => [false];
        yield 'a cancellation' => [true];
    }

    #[DataProvider('ways')]
    public function testEndingAStreamWithABacklogDropsItAndTheSocketWithinASecond(bool $cancelled): void
    {
        [$url, $closed] = $this->gateway();
        $session = ObjectSerializer::deserialize((object) ['subprotocol' => 'traderspost.v1', 'endpoints' => (object) ['market' => (object) ['url' => $url, 'ticket' => 't']]], StreamingSession::class);
        \assert($session instanceof StreamingSession);
        $stream = new Stream(static fn (): StreamingSession => $session, [Subscription::quotes(['AAPL'])], new StreamOptions(queueSize: 2), new AmpConnector());
        $cancel = new DeferredCancellation();
        $read = 0;
        $ended = null;

        foreach ($stream->messages($cancel->getCancellation()) as $message) {
            delay(0.001); // slower than the frames arrive

            if (++$read === 5) {
                $ended = hrtime(true);
                $cancelled ? $cancel->cancel() : $stream->stop();
            }

            self::assertLessThanOrEqual(5, $read, 'nothing follows the message in hand, however much waits');
        }

        $closed->await();
        self::assertLessThan(1.6, (hrtime(true) - $ended) / 1e9);
    }

    /**
     * A gateway that sends a thousand frames and reads what it is sent without ever answering.
     *
     * @return array{string, Future<null>} its address, and what completes when the client drops the socket
     */
    private function gateway(): array
    {
        $server = \Amp\Socket\listen('127.0.0.1:0');
        $closed = async(static function () use ($server): void {
            $socket = $server->accept();
            \assert($socket !== null);
            $head = '';

            while (! str_contains($head, "\r\n\r\n")) {
                $head .= (string) $socket->read();
            }

            preg_match('/sec-websocket-key: (\S+)/i', $head, $key);
            $accept = base64_encode(sha1($key[1] . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
            $socket->write("HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: $accept\r\nSec-WebSocket-Protocol: traderspost.v1\r\n\r\n");
            $frame = static fn (string $text): string => "\x81" . chr(strlen($text)) . $text;
            $socket->write($frame('{"type":"hello"}') . str_repeat($frame('{"type":"quote","symbol":"AAPL"}'), 1000));

            while ($socket->read() !== null) {
                // the close frame is never answered
            }

            $server->close();
        });

        return ['ws://127.0.0.1:' . $server->getAddress()->getPort(), $closed];
    }
}
