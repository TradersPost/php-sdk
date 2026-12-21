<?php

// Needs the WebSocket package: composer require amphp/websocket-client
// Run it from the command line (php examples/streaming.php), not under PHP-FPM.

require __DIR__ . '/../vendor/autoload.php';

use Amp\DeferredCancellation;
use Revolt\EventLoop;
use TradersPost\Client;
use TradersPost\Streaming\Message\OrderEvent;
use TradersPost\Streaming\Message\Quote;
use TradersPost\Streaming\Message\Reconnected;
use TradersPost\Streaming\Message\Reconnecting;
use TradersPost\Streaming\Message\Snapshot;
use TradersPost\Streaming\Stream;
use TradersPost\Streaming\StreamException;
use TradersPost\Streaming\Subscription;

// The token comes from the environment variable TRADERSPOST_TOKEN, like every call of the client.
$client = new Client();

// One socket for quotes and one for orders and positions; each is opened only if you subscribe to something it carries.
$stream = Stream::open($client, [
    Subscription::quotes(['AAPL', 'MSFT'], minIntervalMs: 250),
    Subscription::trade(),
]);

// Ctrl+C ends the loop cleanly and closes both sockets.
$cancel = new DeferredCancellation();
EventLoop::onSignal(SIGINT, static fn () => $cancel->cancel());

try {
    foreach ($stream->messages($cancel->getCancellation()) as $message) {
        match (true) {
            $message instanceof Quote => printf("%s bid %s ask %s\n", $message->symbol(), $message->bid(), $message->ask()),
            $message instanceof OrderEvent => printf("order %s: %s\n", $message->orderId() ?? '?', $message->event()),
            $message instanceof Snapshot => printf("snapshot of %s: %d items\n", $message->stream(), count($message->items())),
            // The connection was replaced: what you hold may be stale until the snapshots that follow arrive.
            $message instanceof Reconnected => printf("%s reconnected\n", $message->endpoint->value),
            // Not connected: the session could not be opened (a 503, say) or the socket ended. The next try is in delay() seconds.
            $message instanceof Reconnecting => printf("%s: %s, attempt %d in %.1f s\n", $message->endpoint->value, $message->reason(), $message->attempt(), $message->delay()),
            default => null,
        };
    }
} catch (StreamException $e) {
    // An endpoint cannot be reconnected (access removed, replaced by a newer connection ...): $e->reason says why.
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
