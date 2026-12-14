<?php

declare(strict_types=1);

namespace LarmiasTest\JsonRpc;

use Larmias\Di\Container;
use Larmias\Dispatcher\DispatcherFactory;
use Larmias\JsonRpc\ErrorCode;
use Larmias\JsonRpc\Exceptions\JsonRpcException;
use Larmias\JsonRpc\Message\Request;
use Larmias\JsonRpc\ServiceCollector;
use LarmiasTest\JsonRpc\Service\DemoService;
use LarmiasTest\JsonRpc\Service\UserService;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Group('unit')]
#[CoversNothing]
class ServiceCollectorTest extends TestCase
{
    public function testRegisterMultipleMethodStrings(): void
    {
        $collector = $this->makeCollector();
        $collector->register([
            DemoService::class . '@foo',
            DemoService::class . '@bar',
        ]);

        $foo = $collector->dispatch(new Request(DemoService::class . '@foo', [5]));
        $bar = $collector->dispatch(new Request(DemoService::class . '@bar', ['x']));

        $this->assertNull($foo->getError());
        $this->assertSame(['id' => 5, 'name' => 'foo'], $foo->getResult());
        $this->assertNull($bar->getError());
        $this->assertSame('bar:x', $bar->getResult());
    }

    public function testRegisterClassMethodPair(): void
    {
        $collector = $this->makeCollector();
        $collector->register([DemoService::class, 'foo']);

        $response = $collector->dispatch(new Request(DemoService::class . '@foo', [9]));

        $this->assertNull($response->getError());
        $this->assertSame(9, $response->getResult()['id']);
    }

    public function testRegisterInvalidFormatThrows(): void
    {
        $this->expectException(JsonRpcException::class);

        $this->makeCollector()->register('NoMethodSeparator');
    }

    public function testRegisterServiceWithMissingClassThrows(): void
    {
        $this->expectException(JsonRpcException::class);

        $this->makeCollector()->registerService('App\Service\NotExists');
    }

    public function testDispatchMethodNotFoundUsesStandardCode(): void
    {
        $response = $this->makeCollector()->dispatch(new Request('Missing@Service'));

        $this->assertNotNull($response->getError());
        $this->assertSame(ErrorCode::METHOD_NOT_FOUND, $response->getError()->getCode());
    }

    public function testDispatchMissingParamUsesInvalidParamsCode(): void
    {
        $collector = $this->makeCollector();
        $collector->registerService(UserService::class);

        $response = $collector->dispatch(new Request(UserService::class . '@getUserInfo', []));

        $this->assertNotNull($response->getError());
        $this->assertSame(ErrorCode::INVALID_PARAMS, $response->getError()->getCode());
    }

    public function testDispatchPreservesServiceExceptionCode(): void
    {
        $collector = $this->makeCollector();
        $collector->registerService(DemoService::class);

        $response = $collector->dispatch(new Request(DemoService::class . '@fail'));

        $this->assertNotNull($response->getError());
        $this->assertSame(1234, $response->getError()->getCode());
        $this->assertSame('boom', $response->getError()->getMessage());
    }

    public function testDispatchTypeErrorUsesInvalidParamsCode(): void
    {
        $collector = $this->makeCollector();
        $collector->registerService(DemoService::class);

        $response = $collector->dispatch(new Request(DemoService::class . '@foo', ['abc']));

        $this->assertNotNull($response->getError());
        $this->assertSame(ErrorCode::INVALID_PARAMS, $response->getError()->getCode());
        $this->assertSame('Invalid method params', $response->getError()->getMessage());
    }

    public function testDispatchEchoesIntegerId(): void
    {
        $collector = $this->makeCollector();
        $collector->registerService(DemoService::class);

        $response = $collector->dispatch(new Request(DemoService::class . '@foo', [1], '2.0', 42));

        $this->assertSame(42, $response->getId());
    }

    private function makeCollector(): ServiceCollector
    {
        return new ServiceCollector(new DispatcherFactory(new Container()));
    }
}
