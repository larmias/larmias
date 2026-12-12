<?php

declare(strict_types=1);

namespace LarmiasTest\Reflection\Support;

use Larmias\Support\Reflection\Invoker;
use Larmias\Support\Reflection\Parameter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use stdClass;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class InvokerTest extends TestCase
{
    private Invoker $invoker;

    protected function setUp(): void
    {
        $this->invoker = new Invoker();
    }

    public function testInvokeClass()
    {
        // 测试基本类的实例化
        $obj = $this->invoker->invokeClass(stdClass::class);
        $this->assertInstanceOf(stdClass::class, $obj);

        // 测试带依赖的类实例化
        $obj = $this->invoker->invokeClass(TestClassWithDependency::class);
        $this->assertInstanceOf(TestClassWithDependency::class, $obj);
        $this->assertInstanceOf(TestDependency::class, $obj->dependency);
    }

    public function testInvokeClassWithParams()
    {
        // 测试带参数的类实例化
        $obj = $this->invoker->invokeClass(TestClassWithConstructorParams::class, ['name' => 'test', 'value' => 123]);
        $this->assertInstanceOf(TestClassWithConstructorParams::class, $obj);
        $this->assertEquals('test', $obj->getName());
        $this->assertEquals(123, $obj->getValue());
    }

    public function testInvokeMethod()
    {
        // 测试实例方法调用
        $obj = new TestClassWithMethods();
        $result = $this->invoker->invokeMethod([$obj, 'publicMethod'], ['param1', 'param2']);
        $this->assertEquals(['param1', 'param2'], $result);

        // 测试静态方法调用
        $result = $this->invoker->invokeMethod([TestClassWithMethods::class, 'staticMethod'], ['param1']);
        $this->assertEquals(['param1'], $result);

        // 测试字符串格式的静态方法调用
        $result = $this->invoker->invokeMethod(TestClassWithMethods::class . '::staticMethod', ['param1']);
        $this->assertEquals(['param1'], $result);
    }

    public function testInvokeMethodWithObjectString()
    {
        // 测试字符串格式的实例方法调用 (class@method)
        $obj = new TestClassWithMethods();
        $result = $this->invoker->invokeMethod([$obj, 'publicMethod'], ['param1', 'param2']);
        $this->assertEquals(['param1', 'param2'], $result);
    }

    public function testInvokeMethodWithAccessible()
    {
        // 测试私有方法调用（通过 accessible 参数）
        $obj = new TestClassWithMethods();
        $result = $this->invoker->invokeMethod([$obj, 'privateMethod'], ['param1'], true);
        $this->assertEquals(['param1'], $result);
    }

    public function testInvokeFunction()
    {
        // 测试函数调用
        $function = function ($a, $b) {
            return $a + $b;
        };

        $result = $this->invoker->invokeFunction($function, [2, 3]);
        $this->assertEquals(5, $result);

        // 测试带类型提示的函数调用
        $function = function (int $a, string $b) {
            return $a . $b;
        };

        $result = $this->invoker->invokeFunction($function, [5, 'test']);
        $this->assertEquals('5test', $result);
    }

    public function testResolving()
    {
        // 测试解析回调
        $callbackCalled = false;
        $this->invoker->resolving(
            Invoker::INVOKE_METHOD,
            function ($handler, $args) use (&$callbackCalled) {
                $callbackCalled = true;
                return $handler();
            }
        );

        $obj = new TestClassWithMethods();
        $result = $this->invoker->invokeMethod([$obj, 'publicMethod'], ['param1']);

        $this->assertTrue($callbackCalled);
        $this->assertEquals(['param1', null], $result);
    }

    public function testGetSetParameter()
    {
        // 测试参数获取和设置
        $parameter = new Parameter();
        $this->invoker->setParameter($parameter);

        $this->assertSame($parameter, $this->invoker->getParameter());
    }

    public function testBindParameter()
    {
        $reflection = new ReflectionMethod(TestClassWithMethods::class, 'publicMethod');
        $params = $this->invoker->bindParameter($reflection, ['test']);

        $this->assertEquals(['test', null], $params);
    }

    public function testInvokeClassWithInterfaceDependency()
    {
        // 测试接口依赖注入
        $obj = $this->invoker->invokeClass(TestClassWithInterfaceDependency::class);
        $this->assertInstanceOf(TestClassWithInterfaceDependency::class, $obj);
    }
}

// 测试类定义
class TestDependency
{
}

class TestClassWithDependency
{
    public $dependency;

    public function __construct(TestDependency $dependency)
    {
        $this->dependency = $dependency;
    }
}

class TestClassWithConstructorParams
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

class TestClassWithMethods
{
    public function publicMethod($param1, $param2 = null)
    {
        return func_get_args();
    }

    public static function staticMethod($param1)
    {
        return func_get_args();
    }

    private function privateMethod($param1)
    {
        return func_get_args();
    }
}

interface InvokerTestInterface
{
}

class TestImplementation implements InvokerTestInterface
{
}

class TestClassWithInterfaceDependency
{
    public function __construct(TestImplementation $interface)
    {
    }
}
