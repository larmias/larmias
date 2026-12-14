<?php

declare(strict_types=1);

namespace LarmiasTest\Coroutine;

use Larmias\Coroutine\Coroutine;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class CoroutineTest extends TestCase
{
    public function testStartExecutesCoroutine()
    {
        $this->runInCoroutine(function (): void {
            $value = null;
            $co = Coroutine::create(function () use (&$value) {
                $value = 'started';
            });
            $this->assertTrue($co->getId() > 0);
            $this->assertEquals('started', $value);
        });
    }

    public function testCoroutineId(): void
    {
        $this->runInCoroutine(function (): void {
            $parentId = Coroutine::id();
            $childId = null;
            Coroutine::create(function () use (&$childId): void {
                $childId = Coroutine::id();
            });
            $this->assertNotSame($parentId, $childId);
        });
    }
}
