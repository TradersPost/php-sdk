<?php

require __DIR__ . '/../vendor/autoload.php';

use TradersPost\Client;

$client = new Client(getenv('TRADERSPOST_TOKEN'));

$strategies = $client->strategies->list(owned: true);

foreach ($strategies->getData() as $strategy) {
    echo $strategy->getId(), ' ', $strategy->getName(), "\n";
}
