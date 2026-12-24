<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use Amp\Cancellation;
use Amp\Http\Client\Connection\DefaultConnectionFactory;
use Amp\Http\Client\Connection\UnlimitedConnectionPool;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Socket\ConnectContext;
use Amp\Socket\DnsSocketConnector;
use Amp\Socket\RetrySocketConnector;
use Amp\Socket\Socket;
use Amp\Socket\SocketAddress;
use Amp\Socket\SocketConnector;

use function Amp\Socket\socketConnector;

/**
 * How the clients the stream makes for itself connect: once. amphp's default makes three attempts, 2 and 4 seconds apart, in silence;
 * the stream has its own back-off and says when it waits. A connector the application set with `Amp\Socket\socketConnector()` is used as it is.
 *
 * @internal
 */
final class OneAttemptConnector implements SocketConnector
{
    /** A client for the session calls and the WebSocket upgrades: no redirect is followed (they hold a token or a ticket) and nothing is retried. */
    public static function client(?ConnectContext $context = null): HttpClient
    {
        return (new HttpClientBuilder())
            ->followRedirects(0)
            ->retry(0)
            ->usingPool(new UnlimitedConnectionPool(new DefaultConnectionFactory(new self(), $context)))
            ->build();
    }

    public function connect(SocketAddress|string $uri, ?ConnectContext $context = null, ?Cancellation $cancellation = null): Socket
    {
        $connector = socketConnector();

        // equal, not identical: it is amphp's own default. One attempt of it still tries every address of the name.
        if ($connector == new RetrySocketConnector(new DnsSocketConnector())) {
            $connector = new DnsSocketConnector();
        }

        return $connector->connect($uri, $context, $cancellation);
    }
}
