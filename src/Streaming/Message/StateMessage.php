<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

/**
 * A change in the state of one endpoint's connection, made by the SDK and not the server: `Connecting`, `Connected`, `Reconnecting` and
 * `Closed`. Catch this class to log or show the state of a stream; none of them ends it.
 */
abstract class StateMessage extends Message
{
}
