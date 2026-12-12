<?php

declare(strict_types=1);

namespace LarmiasTest\Cache;

use Larmias\Cache\Cache;
use Larmias\Cache\Driver\File;
use Larmias\Di\Container;
use Larmias\Event\EventDispatcher;
use Larmias\Event\ListenerProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function function_exists;

#[Group('integration')]
/**
 * 文件驱动必须保证「读改写」的原子性，否则并发自增会互相覆盖。
 * @internal
 * @coversNothing
 */
class FileIncrementConcurrencyTest extends TestCase
{
    public function testConcurrentIncrementDoesNotLoseUpdates(): void
    {
        if (! function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is required.');
        }

        $path = sys_get_temp_dir() . '/larmias-cache-' . bin2hex(random_bytes(6));
        $cache = $this->cache($path);
        $cache->delete('counter');

        $workers = 4;
        $times = 100;
        $processes = [];

        for ($i = 0; $i < $workers; ++$i) {
            $process = proc_open(
                [PHP_BINARY, __DIR__ . '/fixtures/increment_worker.php', $path, 'counter', (string) $times],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );

            $this->assertTrue(is_resource($process), 'Failed to start worker process.');
            $processes[] = $process;
        }

        foreach ($processes as $process) {
            proc_close($process);
        }

        $this->assertSame($workers * $times, (int) $cache->get('counter', 0));
    }

    public function testIncrementKeepsTtl(): void
    {
        $cache = $this->cache(sys_get_temp_dir() . '/larmias-cache-' . bin2hex(random_bytes(6)));

        $cache->set('ttl-counter', 1, 60);
        $this->assertSame(2, $cache->increment('ttl-counter'));

        // 重新写入后仍可在过期前读到
        $this->assertSame(2, (int) $cache->get('ttl-counter'));
    }

    protected function cache(string $path): Cache
    {
        return new Cache(
            new File(Container::getInstance(), ['path' => $path, 'prefix' => 'probe:']),
            'file',
            new EventDispatcher(new ListenerProvider())
        );
    }
}
