<?php

declare(strict_types=1);

namespace LarmiasTest\Support\Reflection;

use InvalidArgumentException;
use Larmias\Support\Reflection\Parameter;
use LarmiasTest\Support\TestCase;
use PHPUnit\Framework\Attributes\Group;
use ReflectionMethod;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ParameterTest extends TestCase
{
    protected function tearDown(): void
    {
        Parameter::setGlobalMakeClassHandler(null);
        parent::tearDown();
    }

    public function testGetArgs(): void
    {
        $this->assertSame([1, 2], Parameter::getArgs([1, 2]));
        $this->assertSame(['a', 'b'], Parameter::getArgs('a', 'b'));
        $this->assertSame([], Parameter::getArgs());
    }

    public function testBindWithoutReflectThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('reflect is null.');

        (new Parameter())->bind();
    }

    public function testBindReflectWithNamedAndPositionalArguments(): void
    {
        $reflect = new ReflectionMethod(ParameterTarget::class, 'describe');
        $parameter = new Parameter();

        $this->assertSame(['Tom', 18], $parameter->bindReflect($reflect, ['firstName' => 'Tom']));
        $this->assertSame(['Jerry', 18], $parameter->bindReflect($reflect, ['first_name' => 'Jerry']));
        $this->assertSame(['Bob', 30], $parameter->bindReflect($reflect, ['Bob', 30]));
        $this->assertSame($reflect, $parameter->getReflect());
    }

    public function testBindReflectThrowsOnMissingRequiredParameter(): void
    {
        $reflect = new ReflectionMethod(ParameterTarget::class, 'describe');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('method param miss:firstName');

        (new Parameter())->bindReflect($reflect);
    }

    public function testInvokeMagicMethod(): void
    {
        $reflect = new ReflectionMethod(ParameterTarget::class, 'describe');
        $parameter = (new Parameter())->setReflect($reflect);

        $this->assertSame(['Tom', 18], $parameter(['firstName' => 'Tom']));
    }

    public function testObjectParameterUsesLocalHandler(): void
    {
        $reflect = new ReflectionMethod(ParameterTarget::class, 'handleDependency');
        $dependency = new ParameterDependency('local');
        $handler = static function (string $className, $parameter) use ($dependency) {
            return $className === ParameterDependency::class ? $dependency : null;
        };

        $args = (new Parameter(null, $handler))->bindReflect($reflect);

        $this->assertSame([$dependency], $args);
    }

    public function testObjectParameterUsesGlobalHandler(): void
    {
        $reflect = new ReflectionMethod(ParameterTarget::class, 'handleDependency');
        $dependency = new ParameterDependency('global');
        Parameter::setGlobalMakeClassHandler(static fn () => $dependency);

        $this->assertSame([$dependency], (new Parameter())->bindReflect($reflect));
    }

    public function testObjectParameterUsesProvidedInstance(): void
    {
        $reflect = new ReflectionMethod(ParameterTarget::class, 'handleDependency');
        $dependency = new ParameterDependency('provided');

        $this->assertSame([$dependency], (new Parameter())->bindReflect($reflect, [$dependency]));
    }

    public function testObjectParameterIsAutoResolved(): void
    {
        $reflect = new ReflectionMethod(ParameterTarget::class, 'handleDependency');

        $args = (new Parameter())->bindReflect($reflect);

        $this->assertCount(1, $args);
        $this->assertInstanceOf(ParameterDependency::class, $args[0]);
    }
}

class ParameterTarget
{
    public function describe(string $firstName, int $age = 18): array
    {
        return [$firstName, $age];
    }

    public function handleDependency(ParameterDependency $dependency): array
    {
        return [$dependency];
    }
}

class ParameterDependency
{
    public function __construct(public string $name = 'default')
    {
    }
}
