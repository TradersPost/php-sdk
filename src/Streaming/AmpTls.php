<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

use Amp\Http\Client\Connection\DefaultConnectionFactory;
use Amp\Http\Client\Connection\UnlimitedConnectionPool;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Socket\ClientTlsContext;
use Amp\Socket\ConnectContext;

/** The amphp client of a stream whose `Client` has a `caFile`: it makes the session calls and the WebSocket upgrades. @internal */
final class AmpTls
{
    public static function trusting(string $caFile): HttpClient
    {
        Dependencies::require(HttpClientBuilder::class, 'amphp/http-client');

        // HTTP/1.1 only: a WebSocket upgrade cannot be made over HTTP/2
        $tls = (new ClientTlsContext(''))->withCaFile($caFile)->withApplicationLayerProtocols(['http/1.1']);

        return (new HttpClientBuilder())
            ->usingPool(new UnlimitedConnectionPool(new DefaultConnectionFactory(connectContext: (new ConnectContext())->withTlsContext($tls))))
            ->build();
    }
}
