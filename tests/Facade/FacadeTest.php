<?php

declare(strict_types=1);

namespace LarmiasTest\Facade;

use Larmias\Contracts\ContainerInterface;
use Larmias\Di\Container;
use Larmias\Facade\AbstractFacade;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class FacadeTest extends TestCase
{
    private ?ContainerInterface $previousContainer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = AbstractFacade::getContainer();
        AbstractFacade::setContainer(null);
    }

    protected function tearDown(): void
    {
        ClosureFacade::clear();
        ObjectFacade::clear();
        StringFacade::clear();
        AbstractFacade::setContainer($this->previousContainer);
        parent::tearDown();
    }

    public function testAccessorResolutionWithContainer(): void
    {
        $container = new Container();
        AbstractFacade::setContainer($container);
        $this->assertSame($container->get(FacadeService::class), StringFacade::createFacade());
        $this->assertSame('from-closure', ClosureFacade::hello());
        $this->assertSame(ClosureFacade::createFacade(), ClosureFacade::createFacade());
        $this->assertSame('from-object', ObjectFacade::hello());
        $this->assertNotSame(FreshClosureFacade::createFacade(), FreshClosureFacade::createFacade());
    }

    public function testClosureAccessorIsInvoked(): void
    {
        $this->assertNull(AbstractFacade::getContainer());
        $this->assertSame('from-closure', ClosureFacade::hello());
        $this->assertSame('from-closure', ClosureFacade::hello());
    }

    public function testObjectAccessorIsCached(): void
    {
        $first = ObjectFacade::getInstance();
        $this->assertSame('from-object', ObjectFacade::hello());
        $this->assertSame($first, ObjectFacade::getInstance());
    }

    public function testMissingClassAccessorThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MissingFacadeClass class not exists.');

        MissingClassFacade::hello();
    }

    public function testContainerAccessorIsUsed(): void
    {
        $service = new FacadeService();
        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->once())
            ->method('make')
            ->with(FacadeService::class, [], false)
            ->willReturn($service);

        AbstractFacade::setContainer($container);

        $this->assertSame($container, AbstractFacade::getContainer());
        $this->assertSame('from-container', StringFacade::hello());
    }
}

class ClosureFacade extends AbstractFacade
{
    public static function getFacadeAccessor(): object|string
    {
        return static fn () => new FacadeService('from-closure');
    }

    public static function clear(): void
    {
        unset(static::$instances[static::class]);
    }
}

class FreshClosureFacade extends ClosureFacade
{
    protected static function alwaysNewInstance(): bool
    {
        return true;
    }
}

class ObjectFacade extends AbstractFacade
{
    public static function getFacadeAccessor(): object|string
    {
        return new FacadeService('from-object');
    }

    public static function getInstance(): object
    {
        return static::createFacade();
    }

    public static function clear(): void
    {
        unset(static::$instances[static::class]);
    }
}

class StringFacade extends AbstractFacade
{
    public static function getFacadeAccessor(): object|string
    {
        return FacadeService::class;
    }

    public static function clear(): void
    {
        unset(static::$instances[static::class]);
    }
}

class MissingClassFacade extends AbstractFacade
{
    public static function getFacadeAccessor(): object|string
    {
        return 'MissingFacadeClass';
    }
}

class FacadeService
{
    public function __construct(private string $value = 'from-container')
    {
    }

    public function hello(): string
    {
        return $this->value;
    }
}
