<?php

declare(strict_types=1);

namespace LarmiasTest\Dispatcher;

use Larmias\Context\ApplicationContext;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Dispatcher\DispatcherFactoryInterface;
use Larmias\Contracts\Dispatcher\RuleInterface;
use Larmias\Dispatcher\AbstractDispatcher;
use Larmias\Dispatcher\DispatcherFactory;
use Larmias\Dispatcher\Dispatchers\Callback;
use Larmias\Dispatcher\Dispatchers\Controller;
use Larmias\Dispatcher\Providers\DispatcherServiceProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class DispatcherTest extends TestCase
{
    private ContainerInterface $container;

    protected function setUp(): void
    {
        $this->container = ApplicationContext::getContainer();
    }

    public function testMakeSelectsDispatcherByHandlerType(): void
    {
        $this->assertInstanceOf(Callback::class, AbstractDispatcher::make($this->container, new DispatcherRule(static fn () => 'ok')));
        $this->assertInstanceOf(Controller::class, AbstractDispatcher::make($this->container, new DispatcherRule('strlen')));
        $this->assertInstanceOf(Controller::class, AbstractDispatcher::make($this->container, new DispatcherRule([new DispatcherControllerFixture(), 'run'])));
        $this->assertInstanceOf(Controller::class, AbstractDispatcher::make($this->container, new DispatcherRule(new DispatcherInvokableFixture())));
    }

    public function testDispatcherAccessors(): void
    {
        $rule = new DispatcherRule(static fn () => 'ok');
        $dispatcher = AbstractDispatcher::make($this->container, $rule);

        $this->assertSame($this->container, $dispatcher->getContainer());
        $this->assertSame($rule, $dispatcher->getRule());
    }

    public function testCallbackDispatch(): void
    {
        $dispatcher = new Callback($this->container, new DispatcherRule(static fn (string $name) => 'hello ' . $name));

        $this->assertSame('hello larmias', $dispatcher->dispatch(['name' => 'larmias']));
    }

    public function testControllerDispatchWithClassMethodString(): void
    {
        $rule = new DispatcherRule(DispatcherControllerFixture::class . '@run');
        $dispatcher = new Controller($this->container, $rule);

        $this->assertSame('run:larmias', $dispatcher->dispatch(['name' => 'larmias']));
    }

    public function testControllerDispatchWithNamespaceOption(): void
    {
        $rule = new DispatcherRule('DispatcherControllerFixture@run', ['namespace' => __NAMESPACE__]);
        $dispatcher = new Controller($this->container, $rule);

        $this->assertSame('run:default', $dispatcher->dispatch());
    }

    public function testControllerDispatchWithObjectArrayAndCallable(): void
    {
        $objectDispatcher = new Controller($this->container, new DispatcherRule([new DispatcherControllerFixture(), 'run']));
        $this->assertSame('run:object', $objectDispatcher->dispatch(['name' => 'object']));

        $functionDispatcher = new Controller($this->container, new DispatcherRule('strtoupper'));
        $this->assertSame('ABC', $functionDispatcher->dispatch(['abc']));

        $invokableDispatcher = new Controller($this->container, new DispatcherRule(new DispatcherInvokableFixture()));
        $this->assertSame('invoked', $invokableDispatcher->dispatch());
    }

    public function testControllerRejectsMalformedHandlers(): void
    {
        foreach (['NotAValidHandler', [new DispatcherControllerFixture()], [DispatcherControllerFixture::class, '']] as $handler) {
            try {
                (new Controller($this->container, new DispatcherRule($handler)))->dispatch();
                $this->fail('Expected malformed handler to be rejected.');
            } catch (RuntimeException $e) {
                $this->assertSame('controller handler parse error', $e->getMessage());
            }
        }
    }

    public function testFactoryAndServiceProvider(): void
    {
        $factory = new DispatcherFactory($this->container);
        $this->assertInstanceOf(Callback::class, $factory->make(new DispatcherRule(static fn () => 1)));
        $this->assertInstanceOf(Controller::class, $factory->make(new DispatcherRule('strlen')));

        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->once())
            ->method('bindIf')
            ->with([DispatcherFactoryInterface::class => DispatcherFactory::class]);

        (new DispatcherServiceProvider($container))->register();
        (new DispatcherServiceProvider($container))->boot();
    }
}

class DispatcherRule implements RuleInterface
{
    public function __construct(private mixed $handler, private array $option = [])
    {
    }

    public function getHandler(): mixed
    {
        return $this->handler;
    }

    public function getOption(?string $name = null): mixed
    {
        return $name === null ? $this->option : ($this->option[$name] ?? null);
    }
}

class DispatcherControllerFixture
{
    public function run(string $name = 'default'): string
    {
        return 'run:' . $name;
    }
}

class DispatcherInvokableFixture
{
    public function __invoke(): string
    {
        return 'invoked';
    }
}
