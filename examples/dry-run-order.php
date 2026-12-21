<?php

// Lists your strategies, then previews an order: a dry run changes nothing and sends nothing to the broker.

require __DIR__ . '/../vendor/autoload.php';

use TradersPost\Client;
use TradersPost\Exception\ApiErrorException;
use TradersPost\Exception\TradersPostException;
use TradersPost\Model\CreateOrderInput;
use TradersPost\Model\OrderSide;
use TradersPost\Model\OrderType;

$client = new Client(); // reads TRADERSPOST_TOKEN; pass baseUrl: ... for another server

foreach ($client->strategies()->listAll(owned: true) as $strategy) {
    echo $strategy->getId(), ' ', $strategy->getName(), "\n";
}

$account = getenv('TRADERSPOST_CONNECTION_ACCOUNT_ID');

if ($account !== false && $account !== '') {
    $order = new CreateOrderInput(symbol: 'AAPL', side: OrderSide::BUY, orderType: OrderType::MARKET, quantity: '1');

    try {
        $plan = $client->orders()->previewCreate($account, $order);

        echo 'would place ', $plan->getOrder()?->getSymbol(), ' x ', $plan->getOrder()?->getQuantity(), ", estimated ", $plan->getEstimated()?->getNotional() ?? 'unknown', "\n";

        foreach ($plan->getWarnings() ?? [] as $warning) {
            echo 'warning: ', $warning, "\n";
        }

        foreach ($plan->getBlockedBy() ?? [] as $reason) {
            echo 'blocked: ', $reason, "\n";
        }
    } catch (ApiErrorException $e) {
        // The API answered: its status, its stable code and the request id to quote to support.
        fwrite(STDERR, $e->status . ' ' . ($e->problemCode ?? '') . ' ' . $e->getMessage() . ' (request ' . ($e->requestId ?? '-') . ")\n");
        exit(1);
    } catch (TradersPostException $e) {
        // No answer, a timeout or an argument the SDK refused.
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
}
