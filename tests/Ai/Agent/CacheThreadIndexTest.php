<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Agent;

use Larmias\Ai\Agent\Memory\CacheThreadIndex;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Cache\Cache;
use Larmias\Cache\Driver\Memory;
use Larmias\Di\Container;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function random_bytes;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class CacheThreadIndexTest extends TestCase
{
    public function testTouchRetriesAndSucceedsBeforeLimit(): void
    {
        $driver = $this->driver();
        $driver->failures = 2;
        $index = new CacheThreadIndex(new Cache($driver), ['max_retries' => 3]);

        $index->touch('thread-1', 'first');

        $this->assertSame(0, $driver->failures);
        $this->assertSame('thread-1', $index->all()[0]['id']);
    }

    public function testTouchThrowsAfterRetryLimit(): void
    {
        $driver = $this->driver();
        $driver->failures = 5;
        $index = new CacheThreadIndex(new Cache($driver), ['max_retries' => 2]);

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('could not be updated');

        $index->touch('thread-1', 'first');
    }

    public function testForgetAlsoHasRetryLimit(): void
    {
        $driver = $this->driver();
        $index = new CacheThreadIndex(new Cache($driver), ['max_retries' => 2]);
        $index->touch('thread-1', 'first');

        $driver->failures = 5;

        try {
            $index->forget('thread-1');
            $this->fail('forget() should throw after retry limit.');
        } catch (AiException $e) {
            $this->assertStringContainsString('could not be removed', $e->getMessage());
        }

        $driver->failures = 0;
        $this->assertSame('thread-1', $index->all()[0]['id']);
    }

    private function driver(): Memory
    {
        return new class(Container::getInstance(), ['prefix' => 'thread-index-test:' . bin2hex(random_bytes(4)) . ':']) extends Memory {
            public int $failures = 0;

            public function compareAndSwap(string $key, ?string $expected, ?string $replacement, int $ttl): bool
            {
                if ($this->failures > 0) {
                    --$this->failures;

                    return false;
                }

                return parent::compareAndSwap($key, $expected, $replacement, $ttl);
            }
        };
    }
}
