<?php

// Points the client at a development or staging stack with a private certificate authority. Nothing here runs against the API.

require __DIR__ . '/../vendor/autoload.php';

use GuzzleHttp\Client as Guzzle;
use TradersPost\Client;
use TradersPost\Streaming\StreamOptions;

// 1. Options: the address is only ever what you pass. The REST calls trust the CA through the HTTP client you give.
$client = new Client(
    token: 'tp_pat_dev',
    baseUrl: 'https://api.dev.example.test',
    gatewayUrl: 'wss://stream.dev.example.test',
    httpClient: new Guzzle(['timeout' => 30.0, 'verify' => '/path/to/dev-ca.pem']),
);

// 2. For development, tests and the CI of your own app: the variables TRADERSPOST_TOKEN, TRADERSPOST_BASE_URL and TRADERSPOST_GATEWAY_URL,
//    read only when you call fromEnv (an argument still wins; an empty variable is not set).
$fromTheEnvironment = Client::fromEnv(httpClient: new Guzzle(['timeout' => 30.0, 'verify' => '/path/to/dev-ca.pem']));

// 3. For one stream only, the gateway option wins over the client's gatewayUrl. A path on a gateway is kept as a prefix.
$options = new StreamOptions(gatewayUrl: 'wss://stream.dev.example.test/tp');
