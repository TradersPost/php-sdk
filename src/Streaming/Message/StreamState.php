<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

/** The state of an upstream connection in `account.status` and `source.status`. A state the SDK does not know reads as null from `AccountStatus::knownState()`; `state()` keeps the raw string. */
enum StreamState: string
{
    case Connecting = 'connecting';
    case Open = 'open';
    case Reconnecting = 'reconnecting';
    case Closed = 'closed';
}
