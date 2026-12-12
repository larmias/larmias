<?php

declare(strict_types=1);

namespace LarmiasTest\Support\Reflection;

use Larmias\Support\Reflection\ReflectionManager;
use Larmias\Support\Reflection\StaticClassInvoker;
use LarmiasTest\Support\TestCase;
use PHPUnit\Framework\Attributes\Group;
use ReflectionMethod;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class StaticClassInvokerTest extends TestCase
{
    public function testGetMethodReflect(): void
    {
        $fromString = StaticClassInvoker::getMethodReflect(StaticInvokerTarget::class . '::sum');
        $fromArray = StaticClassInvoker::getMethodReflect([StaticInvokerTarget::class, 'sum']);

        $this->assertInstanceOf(ReflectionMethod::class, $fromString);
        $this->assertSame($fromString, $fromArray);
        $this->assertTrue($fromString->isStatic());
    }

    public function testInvoke(): void
    {
        $this->assertSame(7, StaticClassInvoker::invoke(StaticInvokerTarget::class . '::sum', [3, 4]));
        $this->assertSame('secret', StaticClassInvoker::invoke([StaticInvokerTarget::class, 'secret'], [], true));
    }

    public function testInvokeMethod(): void
    {
        $method = ReflectionManager::reflectMethod(StaticInvokerTarget::class, 'greet');

        $this->assertSame('hello larmias', StaticClassInvoker::invokeMethod($method, ['larmias']));
    }
}

class StaticInvokerTarget
{
    public static function sum(int $a, int $b): int
    {
        return $a + $b;
    }

    public static function greet(string $name): string
    {
        return 'hello ' . $name;
    }

    private static function secret(): string
    {
        return 'secret';
    }
}
