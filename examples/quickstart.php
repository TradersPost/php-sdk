<?php

require __DIR__ . '/../vendor/autoload.php';

use TradersPost\Sdk\Generated\Api\StrategiesApi;
use TradersPost\Sdk\Generated\Configuration;

$configuration = Configuration::getDefaultConfiguration()->setAccessToken(getenv('TRADERSPOST_TOKEN'));

$strategies = (new StrategiesApi(config: $configuration))->strategiesList(owned: true);

foreach ($strategies->getData() as $strategy) {
    echo $strategy->getId(), ' ', $strategy->getName(), "\n";
}
