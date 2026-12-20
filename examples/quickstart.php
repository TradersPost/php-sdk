<?php

require __DIR__ . '/../vendor/autoload.php';

use TradersPost\Client;

// The token comes from the environment variable TRADERSPOST_TOKEN. The API is https://api.traderspost.io, or the host of TRADERSPOST_BASE_URL.
$client = new Client();

$strategies = $client->strategies()->list(owned: true);

foreach ($strategies->getData() ?? [] as $strategy) {
    echo $strategy->getId(), ' ', $strategy->getName(), "\n";
}
