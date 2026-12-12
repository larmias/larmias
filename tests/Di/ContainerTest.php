<?php

declare(strict_types=1);

namespace LarmiasTest\Di;

use Larmias\Di\Container;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ContainerTest extends TestCase
{
    private Container $container;

    protected function setUp(): void
    {
        $this->container = new Container();
    }

    public function testGetInstance()
    {
        $container1 = Container::getInstance();
        $container2 = Container::getInstance();
        $this->assertSame($container1, $container2);
    }

    public function testSetInstance()
    {
        $newContainer = new Container();
        $previous = Container::getInstance();
        try {
            Container::setInstance($newContainer);
            $this->assertSame($newContainer, Container::getInstance());
        } finally {
            Container::setInstance($previous);
        }
    }

    public function testBindAndMake()
    {
        $this->container->bind('test_service', function () {
            return new TestService();
        });

        $instance = $this->container->make('test_service');
        $this->assertInstanceOf(TestService::class, $instance);
    }

    public function testBindClass()
    {
        $this->container->bind(TestService::class);
        $instance = $this->container->make(TestService::class);
        $this->assertInstanceOf(TestService::class, $instance);
    }

    public function testBindIf()
    {
        $this->container->bindIf('test_service', function () {
            return new TestService();
        });

        $instance = $this->container->make('test_service');
        $this->assertInstanceOf(TestService::class, $instance);

        // 再次使用 bindIf 不会覆盖
        $this->container->bindIf('test_service', function () {
            return new AnotherTestService();
        });

        $instance2 = $this->container->make('test_service');
        $this->assertInstanceOf(TestService::class, $instance2);
    }

    public function testBindIfClass()
    {
        $this->container->bindIf('test_service', TestService::class);
        $this->container->bindIf('test_service', AnotherTestService::class);
        $instance = $this->container->make('test_service');
        $this->assertInstanceOf(TestService::class, $instance);
        $this->container->bind('test_service', AnotherTestService::class);
        $instance = $this->container->make('test_service');
        $this->assertInstanceOf(AnotherTestService::class, $instance);
    }

    public function testInstance()
    {
        $service = new TestService();
        $this->container->bind('test_service', $service);

        $instance = $this->container->make('test_service');
        $this->assertSame($service, $instance);
    }

    public function testGetAlias()
    {
        $this->container->bind('alias', 'original_class');
        $this->container->bind('original_class', 'final_class');

        $this->assertEquals('final_class', $this->container->getAlias('alias'));
        $this->assertEquals('final_class', $this->container->getAlias('original_class'));
    }

    public function testGet()
    {
        $this->container->bind('test_service', function () {
            return new TestService();
        });

        $instance = $this->container->get('test_service');
        $this->assertInstanceOf(TestService::class, $instance);
    }

    public function testHas()
    {
        $this->container->bind('test_service', function () {
            return new TestService();
        });

        $this->assertTrue($this->container->has('test_service'));
        $this->assertFalse($this->container->has('nonexistent_service'));
    }

    public function testExists()
    {
        $service = new TestService();
        $this->container->bind('test_service', $service);

        $this->assertTrue($this->container->exists('test_service'));
        $this->assertFalse($this->container->exists('nonexistent_service'));
    }

    public function testUnbind()
    {
        $service = new TestService();
        $this->container->bind('test_service', $service);

        $this->assertTrue($this->container->exists('test_service'));
        $this->container->unbind('test_service');
        $this->assertFalse($this->container->exists('test_service'));
    }

    public function testMakeWithParameters()
    {
        $instance = $this->container->make(TestServiceWithParams::class, ['name' => 'test', 'value' => 123]);
        $this->assertInstanceOf(TestServiceWithParams::class, $instance);
        $this->assertEquals('test', $instance->getName());
        $this->assertEquals(123, $instance->getValue());
    }

    public function testMakeWithNewInstance()
    {
        $this->container->bind('test_service', function () {
            return new TestService();
        });

        $instance1 = $this->container->make('test_service');
        $instance2 = $this->container->make('test_service');
        $this->assertSame($instance1, $instance2);

        $instance3 = $this->container->make('test_service', [], true);
        $this->assertNotSame($instance1, $instance3);
    }

    public function testInvokeFunction()
    {
        $result = $this->container->invokeFunction(function ($a, $b) {
            return $a + $b;
        }, [2, 3]);

        $this->assertEquals(5, $result);
    }

    public function testInvokeClass()
    {
        $instance = $this->container->invokeClass(TestService::class);
        $this->assertInstanceOf(TestService::class, $instance);
    }

    public function testInvokeMethod()
    {
        $service = new TestService();
        $result = $this->container->invokeMethod([$service, 'getName']);
        $this->assertEquals('TestService', $result);
    }

    public function testInvoke()
    {
        // 测试闭包调用
        $result = $this->container->invoke(function ($a, $b) {
            return $a + $b;
        }, [2, 3]);

        $this->assertEquals(5, $result);

        // 测试方法调用
        $service = new TestService();
        $result = $this->container->invoke([$service, 'getName']);
        $this->assertEquals('TestService', $result);
    }

    public function testArrayAccess()
    {
        $this->container['test_service'] = function () {
            return new TestService();
        };

        $this->assertTrue(isset($this->container['test_service']));
        $this->assertInstanceOf(TestService::class, $this->container['test_service']);

        unset($this->container['test_service']);
        $this->assertFalse($this->container->exists('test_service'));
    }

    public function testCountable()
    {
        $service = new TestService();
        $this->container->bind('test_service', $service);
        $this->assertEquals(4, $this->container->count());
    }

    public function testIteratorAggregate()
    {
        $service1 = new TestService();
        $service2 = new AnotherTestService();

        $this->container->bind('service1', $service1);
        $this->container->bind('service2', $service2);

        $count = 0;
        foreach ($this->container as $instance) {
            ++$count;
        }

        $this->assertEquals(5, $count);
    }

    public function testResolving()
    {
        $callbackCalled = false;
        $this->container->resolving('test_service', function () use (&$callbackCalled) {
            $callbackCalled = true;
        });

        $this->container->bind('test_service', function () {
            return new TestService();
        });

        $instance = $this->container->make('test_service');

        $this->assertTrue($callbackCalled);
        $this->assertInstanceOf(TestService::class, $instance);
    }

    public function testGlobalResolving()
    {
        $callbackCalled = false;
        $this->container->resolving(function ($instance, $container) use (&$callbackCalled) {
            $callbackCalled = true;
        });

        $instance = $this->container->make(TestService::class);

        $this->assertTrue($callbackCalled);
        $this->assertInstanceOf(TestService::class, $instance);
    }

    public function testHasIncludesRegisteredInstances(): void
    {
        $service = new TestService();
        $this->container->bind('shared_service', $service);

        $this->assertTrue($this->container->has('shared_service'));
        $this->assertTrue(isset($this->container['shared_service']));
        $this->assertSame($service, $this->container->make('shared_service'));
    }

    public function testUnbindingAliasPreservesSharedFactoryAndInstance(): void
    {
        $this->container->bind('factory', static fn () => new TestService());
        $this->container->bind('first_alias', 'factory');
        $this->container->bind('second_alias', 'factory');
        $instance = $this->container->get('first_alias');

        unset($this->container['first_alias']);
        $this->assertFalse($this->container->has('first_alias'));
        $this->assertTrue($this->container->has('factory'));
        $this->assertSame($instance, $this->container->get('second_alias'));
        $this->assertSame($instance, $this->container->get('factory'));
    }

    public function testUnbindRemovesBindingAsWell(): void
    {
        $this->container->bind('test_service', function () {
            return new TestService();
        });

        $this->assertTrue($this->container->has('test_service'));
        $this->container->unbind('test_service');
        $this->assertFalse($this->container->has('test_service'));

        $this->expectException(Throwable::class);
        $this->container->make('test_service');
    }
}

// 测试用类
class TestService
{
    public function getName(): string
    {
        return 'TestService';
    }
}

class AnotherTestService
{
    public function getName(): string
    {
        return 'AnotherTestService';
    }
}

class TestServiceWithParams
{
    private string $name;

    private int $value;

    public function __construct(string $name, int $value)
    {
        $this->name = $name;
        $this->value = $value;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getValue(): int
    {
        return $this->value;
    }
}
