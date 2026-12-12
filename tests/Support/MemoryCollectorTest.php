<?php

declare(strict_types=1);

namespace LarmiasTest\Support;

use Larmias\Support\MemoryCollector;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class MemoryCollectorTest extends TestCase
{
    public function testSetGetHasAndSize(): void
    {
        $collector = new MemoryCollector();

        $this->assertTrue($collector->set('name', 'value'));
        $this->assertTrue($collector->has('name'));
        $this->assertSame(1, $collector->size());
        $this->assertSame('value', $collector->get('name'));
        $this->assertSame('fallback', $collector->get('missing', 'fallback'));
        $this->assertNull($collector->get('missing'));
    }

    public function testExpiredValue(): void
    {
        $collector = new MemoryCollector();
        $collector->set('expired', 'value', time() - 10);

        $this->assertTrue($collector->has('expired'));
        $this->assertSame('default', $collector->get('expired', 'default'));
        $this->assertFalse($collector->has('expired'));
        $this->assertSame(0, $collector->size());
    }

    public function testIncrementAndDecrement(): void
    {
        $collector = new MemoryCollector();

        $this->assertSame(1, $collector->increment('counter'));
        $this->assertTrue($collector->has('counter'));
        $this->assertSame(4, $collector->increment('counter', 3));
        $this->assertSame(2, $collector->decrement('counter', 2));
        $this->assertSame(1, $collector->decrement('counter'));
    }

    public function testDeleteClearAndClearPrefix(): void
    {
        $collector = new MemoryCollector();
        $collector->set('user:1', 'one');
        $collector->set('user:2', 'two');
        $collector->set('config:name', 'test');

        $this->assertTrue($collector->delete('user:1'));
        $this->assertFalse($collector->has('user:1'));

        $this->assertTrue($collector->clearPrefix('user:'));
        $this->assertSame(1, $collector->size());
        $this->assertTrue($collector->has('config:name'));

        $this->assertTrue($collector->clear());
        $this->assertSame(0, $collector->size());
    }

    public function testInstanceIsSingleton(): void
    {
        $this->assertSame(MemoryCollector::instance(), MemoryCollector::instance());
    }

    public function testLoopClearExpiredIsSafeWithoutTimer(): void
    {
        $collector = new MemoryCollector(['loop_clear_expired' => true]);

        $this->assertIsBool($collector->isSupportLoopClearExpired());
        $collector->loopClearExpired(true);
        $collector->loopClearExpired(false);

        $this->assertSame(0, $collector->size());
    }
}
