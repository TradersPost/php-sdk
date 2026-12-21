<?php

declare(strict_types=1);

namespace TradersPost\Streaming;

/** The two WebSocket endpoints: market data (quotes) and trading (orders and positions). Each has its own socket, session ticket and loop. */
enum Endpoint: string
{
    case Market = 'market';
    case Trading = 'trading';
}
