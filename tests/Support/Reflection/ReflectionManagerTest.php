<?php

declare(strict_types=1);

namespace LarmiasTest\Support\Reflection;

use InvalidArgumentException;
use Larmias\Support\Reflection\ReflectionManager;
use LarmiasTest\Support\TestCase;
use PHPUnit\Framework\Attributes\Group;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionProperty;
use Stringable;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ReflectionManagerTest extends TestCase
{
    public function testReflectClass(): void
    {
        $first = ReflectionManager::reflectClass(ManagerTarget::class);
        $second = ReflectionManager::reflectClass(new ManagerTarget());

        $this->assertInstanceOf(ReflectionClass::class, $first);
        $this->assertSame($first, $second);
    }

    public function testReflectClassAcceptsInterface(): void
    {
        $this->assertInstanceOf(ReflectionClass::class, ReflectionManager::reflectClass(Stringable::class));
    }

    public function testReflectMissingClassThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Class Not\Exists\Class not exist');

        ReflectionManager::reflectClass('Not\Exists\Class');
    }

    public function testReflectMethod(): void
    {
        $reflection = ReflectionManager::reflectMethod(ManagerTarget::class, 'run');
        $staticReflection = ReflectionManager::reflectMethod(ManagerTarget::class, 'staticRun', true);

        $this->assertInstanceOf(ReflectionMethod::class, $reflection);
        $this->assertTrue($staticReflection->isStatic());
        $this->assertSame($reflection, ReflectionManager::reflectMethod(new ManagerTarget(), 'run'));
    }

    public function testReflectMissingMethodThrows(): void
    {
        $this->expectException(ReflectionException::class);

        ReflectionManager::reflectMethod(ManagerTarget::class, 'missing');
    }

    public function testReflectProperty(): void
    {
        $reflection = ReflectionManager::reflectProperty(ManagerTarget::class, 'name');

        $this->assertInstanceOf(ReflectionProperty::class, $reflection);
        $this->assertSame($reflection, ReflectionManager::reflectProperty(new ManagerTarget(), 'name'));
    }

    public function testReflectMissingPropertyThrows(): void
    {
        $this->expectException(ReflectionException::class);

        ReflectionManager::reflectProperty(ManagerTarget::class, 'missing');
    }
}

class ManagerTarget
{
    protected string $name = 'target';

    public function run(): string
    {
        return $this->name;
    }

    public static function staticRun(): string
    {
        return 'static';
    }
}
