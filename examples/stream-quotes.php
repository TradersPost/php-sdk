<?php

// Needs the WebSocket package: composer require amphp/websocket-client
// Run it from the command line (php examples/stream-quotes.php), not under PHP-FPM.

require __DIR__ . '/../vendor/autoload.php';

use Amp\DeferredCancellation;
use Revolt\EventLoop;
use TradersPost\Client;
use TradersPost\Streaming\Message\Quote;
use TradersPost\Streaming\Message\Reconnecting;
use TradersPost\Streaming\Stream;
use TradersPost\Streaming\StreamException;
use TradersPost\Streaming\Subscription;

// The token comes from the environment variable TRADERSPOST_TOKEN, like every call of the client.
$client = new Client();

$stream = Stream::open($client, [Subscription::quotes(['AAPL', 'BTC-USD'], minIntervalMs: 250)]);

// Ctrl+C ends the loop cleanly and closes the socket.
$cancel = new DeferredCancellation();
EventLoop::onSignal(SIGINT, static fn () => $cancel->cancel());

try {
    foreach ($stream->messages($cancel->getCancellation()) as $message) {
        match (true) {
            $message instanceof Quote => printf("%s bid %s ask %s\n", $message->symbol(), $message->bid(), $message->ask()),
            // Not connected: the session could not be opened or the socket ended. The next try is in delay() seconds.
            $message instanceof Reconnecting => printf("reconnecting in %.1f s\n", $message->delay()),
            default => null,
        };
    }
} catch (StreamException $e) {
    // The endpoint cannot be reconnected (access removed, a token without the scope ...): $e->reason says why.
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
