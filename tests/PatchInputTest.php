<?php

declare(strict_types=1);

namespace TradersPost\Tests;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TradersPost\Client;
use TradersPost\Model\UpdateStrategyInput;
use TradersPost\ObjectSerializer;

/** A change sends what the caller said: a member that is null clears the setting, one that is left out keeps it. */
class PatchInputTest extends TestCase
{
    /** @return iterable<string, array{mixed}> */
    public static function json(): iterable
    {
        $json = '{"name":"Momentum","sides":null}';

        yield 'a JSON text' => [$json];
        yield 'a decoded object' => [json_decode($json)];
        yield 'a decoded array' => [json_decode($json, true)];
    }

    #[DataProvider('json')]
    public function testAModelBuiltFromJsonSendsOnlyTheMembersTheJsonHas(mixed $data): void
    {
        $input = ObjectSerializer::deserialize($data, UpdateStrategyInput::class);

        $this->assertInstanceOf(UpdateStrategyInput::class, $input);
        $this->assertSame(['sides' => null, 'name' => 'Momentum'], $this->sent($input));
    }

    public function testAModelBuiltDirectlySendsWhatWasSet(): void
    {
        $this->assertSame(['name' => 'Momentum'], $this->sent(new UpdateStrategyInput(name: 'Momentum')));
        $this->assertSame(['sides' => null, 'name' => 'Momentum'], $this->sent(new UpdateStrategyInput(name: 'Momentum', sides: null)));
        $this->assertSame(['sides' => null, 'name' => 'Momentum'], $this->sent((new UpdateStrategyInput())->setName('Momentum')->setSides(null)));
    }

    /** @return array<string, mixed> the body of the PATCH */
    private function sent(UpdateStrategyInput $input): array
    {
        $http = new StubHttpClient(new Response(400, [], '{}'));

        try {
            (new Client('token', httpClient: $http))->strategies()->update('s1', body: $input);
        } catch (\TradersPost\Exception\ApiErrorException) {
        }

        $this->assertSame('PATCH', $http->requests[0]->getMethod());

        return json_decode((string) $http->requests[0]->getBody(), true);
    }
}
