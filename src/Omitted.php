<?php

declare(strict_types=1);

namespace TradersPost;

/**
 * The default of a setting of a change (`UpdateStrategyInput` ...) that can be cleared: it stands for "left out", which is not sent and
 * keeps the setting as it is. PHP cannot tell an argument left out from a null one, and null is what clears.
 */
enum Omitted
{
    case Value;
}
