<?php

// Needs the WebSocket package: composer require amphp/websocket-client
// Run it from the command line (php examples/stream-orders.php), not under PHP-FPM.

require __DIR__ . '/../vendor/autoload.php';

use Amp\DeferredCancellation;
use Revolt\EventLoop;
use TradersPost\Client;
use TradersPost\Streaming\Message\OrderEvent;
use TradersPost\Streaming\Message\PositionEvent;
use TradersPost\Streaming\Message\Reconnected;
use TradersPost\Streaming\Message\Snapshot;
use TradersPost\Streaming\Stream;
use TradersPost\Streaming\StreamException;
use TradersPost\Streaming\Subscription;

$client = new Client();

// Orders and positions of every account the token can read.
$stream = Stream::open($client, [Subscription::trade()]);

// Ctrl+C ends the loop cleanly and closes the socket.
$cancel = new DeferredCancellation();
EventLoop::onSignal(SIGINT, static fn () => $cancel->cancel());

try {
    foreach ($stream->messages($cancel->getCancellation()) as $message) {
        match (true) {
            $message instanceof Snapshot => printf("snapshot of %s: %d items\n", $message->stream(), count($message->items())),
            $message instanceof OrderEvent => printf("order %s: %s\n", $message->orderId() ?? '?', $message->event()),
            $message instanceof PositionEvent => printf("position %s: %s\n", $message->toPosition()?->symbol ?? '?', $message->closed() ? 'closed' : 'changed'),
            // The connection was replaced: what you hold may be stale until the snapshots that follow arrive.
            $message instanceof Reconnected => printf("%s reconnected\n", $message->endpoint->value),
            default => null,
        };
    }
} catch (StreamException $e) {
    // The endpoint cannot be reconnected (access removed, replaced by a newer connection ...): $e->reason says why.
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
