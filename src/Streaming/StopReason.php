<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

/** Why an endpoint will not be reconnected: carried by `StreamException`. */
enum StopReason: string
{
    /** Close code 4403: the token was revoked or lost the scope. Do not reconnect. */
    case AccessRemoved = 'access_removed';

    /** Close code 4400: the server could not read a frame. A bug in the client: fix it. */
    case ProtocolError = 'protocol_error';

    /** Close code 4409: a newer connection of the same credential replaced this one. Reconnecting would replace that one in turn. */
    case Replaced = 'replaced';

    /** The session carries no ticket for this endpoint: the token has no scope for it, or (trading) none of its accounts carries orders and positions (TradersPost Paper carries quotes only). A session with no trading endpoint is still good for quotes. */
    case NoScope = 'no_scope';

    /** The server refused the WebSocket upgrade with a status another try cannot change (a 4xx other than 401, 408 and 429). */
    case Refused = 'refused';

    /** The server refused a subscription with an `error`, and no other subscription of the stream is accepted or pending. */
    case SubscriptionRefused = 'subscription_refused';

    /** The connection kept failing and `StreamOptions::$maxAttempts` was reached. */
    case GaveUp = 'gave_up';
}
