<?php

declare(strict_types=1);

namespace TradersPost\Streaming\Message;

/** A message whose type this version of the SDK does not know (and the answers `unsubscribed` and `modified`): read `$raw`. */
final class Unknown extends Message
{
}
