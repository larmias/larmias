<?php

declare(strict_types=1);

namespace LarmiasTest\Support\Reflection;

use Larmias\Support\Reflection\ClassInvoker;
use LarmiasTest\Support\TestCase;
use PHPUnit\Framework\Attributes\Group;
use ReflectionClass;
use ReflectionMethod;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ClassInvokerTest extends TestCase
{
    public function testMakeWithObject(): void
    {
        $object = new ClassInvokerTarget('first');
        $invoker = ClassInvoker::make($object);

        $this->assertSame($object, $invoker->getInstance());
        $this->assertSame(ClassInvokerTarget::class, $invoker->getClassName());
        $this->assertInstanceOf(ReflectionClass::class, $invoker->getReflect());
    }

    public function testMakeWithClassNameAndResolveCallback(): void
    {
        $test = $this;
        $invoker = ClassInvoker::make(ClassInvokerTarget::class, static function (ReflectionMethod $constructor) use ($test) {
            $test->assertSame('__construct', $constructor->getName());
            return ['resolved'];
        });

        $this->assertInstanceOf(ClassInvokerTarget::class, $invoker->getInstance());
        $this->assertSame('resolved', $invoker->getProperty('name'));
    }

    public function testGetSetPropertyAndMagicAccess(): void
    {
        $invoker = new ClassInvoker(new ClassInvokerTarget('first'));

        $this->assertSame('first', $invoker->getProperty('name'));
        $this->assertSame('first', $invoker->name);
        $this->assertSame($invoker, $invoker->setProperty('name', 'second'));
        $this->assertSame('second', $invoker->getProperty('name'));

        $invoker->count = 5;
        $this->assertSame(5, $invoker->getProperty('count'));
    }

    public function testInvokePublicAndPrivateMethods(): void
    {
        $invoker = new ClassInvoker(new ClassInvokerTarget('larmias'));

        $this->assertSame('larmias:world', $invoker->invoke('greet', ['world']));
        $this->assertSame('larmias:magic', $invoker->__call('greet', ['magic']));
        $this->assertSame(2, $invoker->invoke('increment', [2]));

        $method = (new ReflectionClass(ClassInvokerTarget::class))->getMethod('secret');
        $this->assertSame('secret:value', ClassInvoker::invokeMethod([$invoker->getInstance(), $method], ['value'], true));
        $this->assertSame('secret:value', $invoker->invoke('secret', ['value'], true));
    }
}

class ClassInvokerTarget
{
    public int $count = 0;

    private string $name;

    public function __construct(string $name = 'default')
    {
        $this->name = $name;
    }

    public function greet(string $who): string
    {
        return $this->name . ':' . $who;
    }

    public function increment(int $step = 1): int
    {
        return $this->count += $step;
    }

    private function secret(string $value): string
    {
        return 'secret:' . $value;
    }
}
