<?php

declare(strict_types=1);

namespace LarmiasTest\Event;

use Larmias\Contracts\ContainerInterface;
use Larmias\Event\Contracts\ListenerInterface;
use Larmias\Event\EventDispatcher;
use Larmias\Event\EventDispatcherFactory;
use Larmias\Event\ListenerData;
use Larmias\Event\ListenerProvider;
use Larmias\Event\ListenerProviderFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface as PsrContainerInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
use Psr\EventDispatcher\StoppableEventInterface;
use stdClass;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class EventTest extends TestCase
{
    public function testListenerData(): void
    {
        $listener = static fn () => null;
        $data = new ListenerData(TestEvent::class, $listener, 5);

        $this->assertSame(TestEvent::class, $data->event);
        $this->assertSame($listener, $data->listener);
        $this->assertSame(5, $data->priority);
    }

    public function testListenerProviderMatchesEventTypeAndSortsByPriority(): void
    {
        $provider = new ListenerProvider();
        $calls = [];
        $provider->on(TestEvent::class, static function () use (&$calls) {
            $calls[] = 'low';
        });
        $provider->on(TestEvent::class, static function () use (&$calls) {
            $calls[] = 'high';
        }, 10);
        $provider->on(MarkerInterface::class, static function () use (&$calls) {
            $calls[] = 'interface';
        }, 5);
        $provider->on(UnrelatedEvent::class, static function () use (&$calls) {
            $calls[] = 'unrelated';
        });

        (new EventDispatcher($provider))->dispatch(new MarkedChildEvent());

        $this->assertSame(['high', 'interface', 'low'], $calls);
    }

    public function testDispatchReturnsOriginalEvent(): void
    {
        $provider = new ListenerProvider();
        $provider->on(TestEvent::class, static function () {
        });
        $event = new TestEvent();

        $this->assertSame($event, (new EventDispatcher($provider))->dispatch($event));
    }

    public function testPreStoppedEventSkipsAllListeners(): void
    {
        $provider = new ListenerProvider();
        $calls = 0;
        $provider->on(StoppableTestEvent::class, static function () use (&$calls) {
            ++$calls;
        });

        $event = new StoppableTestEvent();
        $event->stopped = true;

        (new EventDispatcher($provider))->dispatch($event);

        $this->assertSame(0, $calls);
    }

    public function testListenerCanStopPropagation(): void
    {
        $provider = new ListenerProvider();
        $calls = [];
        $provider->on(StoppableTestEvent::class, static function ($event) use (&$calls) {
            $calls[] = 'first';
            $event->stopped = true;
        }, 10);
        $provider->on(StoppableTestEvent::class, static function () use (&$calls) {
            $calls[] = 'second';
        }, 1);

        $event = new StoppableTestEvent();
        (new EventDispatcher($provider))->dispatch($event);

        $this->assertSame(['first'], $calls);
    }

    public function testListenerProviderFactoryWithPriorityMap(): void
    {
        $listener = new RecordingListener();
        $container = $this->createMock(PsrContainerInterface::class);
        $container->method('get')->with(RecordingListener::class)->willReturn($listener);

        $provider = ListenerProviderFactory::make($container, [RecordingListener::class => 7]);
        $this->assertInstanceOf(ListenerProviderInterface::class, $provider);

        (new EventDispatcher($provider))->dispatch(new TestEvent());
        $this->assertSame([TestEvent::class], $listener->events);
    }

    public function testListenerProviderFactoryWithList(): void
    {
        $listener = new RecordingListener();
        $container = $this->createMock(PsrContainerInterface::class);
        $container->method('get')->willReturn($listener);

        $provider = ListenerProviderFactory::make($container, [RecordingListener::class]);
        (new EventDispatcher($provider))->dispatch(new TestEvent());

        $this->assertSame([TestEvent::class], $listener->events);
    }

    public function testListenerProviderFactoryIgnoresNonListenerServices(): void
    {
        $container = $this->createMock(PsrContainerInterface::class);
        $container->method('get')->willReturn(new stdClass());

        $provider = ListenerProviderFactory::make($container, [stdClass::class => 1]);

        $this->assertSame([], iterator_to_array($provider->getListenersForEvent(new TestEvent())));
    }

    public function testDispatcherFactory(): void
    {
        $provider = new ListenerProvider();
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with(ListenerProviderInterface::class)->willReturn($provider);

        $dispatcher = EventDispatcherFactory::make($container);
        $event = new TestEvent();

        $this->assertInstanceOf(EventDispatcher::class, $dispatcher);
        $this->assertSame($event, $dispatcher->dispatch($event));
    }
}

class TestEvent
{
}

class ChildEvent extends TestEvent
{
}

interface MarkerInterface
{
}

class MarkedEvent implements MarkerInterface
{
}

class MarkedChildEvent extends TestEvent implements MarkerInterface
{
}

class UnrelatedEvent
{
}

class StoppableTestEvent implements StoppableEventInterface
{
    public bool $stopped = false;

    public function isPropagationStopped(): bool
    {
        return $this->stopped;
    }
}

class RecordingListener implements ListenerInterface
{
    public array $events = [];

    public function listen(): array
    {
        return [TestEvent::class];
    }

    public function process(object $event): void
    {
        $this->events[] = get_class($event);
    }
}
