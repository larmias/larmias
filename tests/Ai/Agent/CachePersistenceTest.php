<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Agent;

use Larmias\Ai\Agent\Persistence\CachePersistence;
use Larmias\Cache\Cache;
use Larmias\Cache\Driver\Memory;
use Larmias\Di\Container;
use Larmias\Event\EventDispatcher;
use Larmias\Event\ListenerProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class CachePersistenceTest extends TestCase
{
    public function testGetReturnsNullWhenAbsent(): void
    {
        $persistence = $this->persistence();

        $this->assertNull($persistence->get('thread-1', 'control'));
    }

    public function testInitializeIfAbsentWritesOnce(): void
    {
        $persistence = $this->persistence();

        $this->assertTrue($persistence->initializeIfAbsent('t1', 'control', 'v1', ['step' => 'first']));
        $this->assertSame('v1', $persistence->get('t1', 'control'));
        $this->assertSame('first', $persistence->get('t1', 'step'));

        $this->assertFalse($persistence->initializeIfAbsent('t1', 'control', 'v2'));
        $this->assertSame('v1', $persistence->get('t1', 'control'));
    }

    public function testWriteIfUnchanged(): void
    {
        $persistence = $this->persistence();
        $persistence->initializeIfAbsent('t2', 'control', 'v1');

        $this->assertFalse($persistence->writeIfUnchanged('t2', 'control', 'v0', ['step' => 'stale']));
        $this->assertNull($persistence->get('t2', 'step'));

        $this->assertTrue($persistence->writeIfUnchanged('t2', 'control', 'v1', ['control' => 'v2', 'step' => 'fresh']));
        $this->assertSame('v2', $persistence->get('t2', 'control'));
        $this->assertSame('fresh', $persistence->get('t2', 'step'));
    }

    public function testDeleteIfUnchanged(): void
    {
        $persistence = $this->persistence();
        $persistence->initializeIfAbsent('t3', 'control', 'v1');
        $persistence->writeIfUnchanged('t3', 'control', 'v1', ['control' => 'v2', 'step' => 'x']);

        $this->assertFalse($persistence->deleteIfUnchanged('t3', 'control', 'v1'));
        $this->assertSame('x', $persistence->get('t3', 'step'));

        $this->assertTrue($persistence->deleteIfUnchanged('t3', 'control', 'v2'));
        $this->assertNull($persistence->get('t3', 'step'));
    }

    public function testPartitionsAreIsolated(): void
    {
        $persistence = $this->persistence();

        $persistence->initializeIfAbsent('a', 'control', 'a1');
        $persistence->initializeIfAbsent('b', 'control', 'b1');

        $this->assertSame('a1', $persistence->get('a', 'control'));
        $this->assertSame('b1', $persistence->get('b', 'control'));
    }

    public function testBinarySafeValues(): void
    {
        $persistence = $this->persistence();
        $binary = "\x00\x01\xff serialized \x80";

        $persistence->initializeIfAbsent('bin', 'control', $binary);

        $this->assertSame($binary, $persistence->get('bin', 'control'));
    }

    protected function persistence(): CachePersistence
    {
        $container = Container::getInstance();
        $cache = new Cache(
            new Memory($container, ['prefix' => 'persist:']),
            'memory',
            new EventDispatcher(new ListenerProvider())
        );

        return new CachePersistence($cache, 'ai:test:flow:', 60);
    }
}
