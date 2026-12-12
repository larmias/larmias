<?php

declare(strict_types=1);

namespace LarmiasTest\Support\Reflection;

use Larmias\Support\Reflection\FunctionInvoker;
use LarmiasTest\Support\TestCase;
use PHPUnit\Framework\Attributes\Group;
use ReflectionFunction;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class FunctionInvokerTest extends TestCase
{
    public function testMakeAndInvokeClosure(): void
    {
        $invoker = FunctionInvoker::make(static fn (int $a, int $b = 2) => $a + $b);

        $this->assertInstanceOf(FunctionInvoker::class, $invoker);
        $this->assertInstanceOf(ReflectionFunction::class, $invoker->getReflect());
        $this->assertSame(5, $invoker->invoke([3]));
        $this->assertSame(7, $invoker->invoke([3, 4]));
    }

    public function testInvokeNamedFunction(): void
    {
        $invoker = new FunctionInvoker('strtoupper');

        $this->assertSame('HELLO', $invoker->invoke(['hello']));
        $this->assertSame('strtoupper', $invoker->getReflect()->getName());
    }
}
