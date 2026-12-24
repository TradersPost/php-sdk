<?php

declare(strict_types=1);

namespace TradersPost\Tests;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/** A PSR-18 client that answers what it is told and remembers what it was asked: a test double for the network. */
final class StubHttpClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<ResponseInterface|Throwable> */
    private array $answers;

    public function __construct(ResponseInterface|Throwable ...$answers)
    {
        $this->answers = array_values($answers);
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $answer           = array_shift($this->answers) ?? throw new \LogicException('The stub has no answer left.');

        if ($answer instanceof Throwable) {
            throw $answer;
        }

        return $answer;
    }

    /**
     * Has the client treat its HTTP client as the SDK's default one, whose errors alone can prove that a write was not sent: the only
     * way to give it what cURL says without a network.
     */
    public static function asTheDefaultClient(\TradersPost\Client $client): \TradersPost\Client
    {
        $transport = (new \ReflectionProperty($client, 'transport'))->getValue($client);
        (new \ReflectionProperty($transport, 'ownClient'))->setValue($transport, true);

        return $client;
    }
}

