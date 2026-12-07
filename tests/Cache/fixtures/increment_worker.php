<?php

declare(strict_types=1);

/**
 * 并发自增的worker，由 FileIncrementConcurrencyTest 启动。
 * 参数：<缓存目录> <键名> <次数>.
 */

use Larmias\Cache\Cache;
use Larmias\Cache\Driver\File;
use Larmias\Di\Container;
use Larmias\Event\EventDispatcher;
use Larmias\Event\ListenerProvider;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[$self, $path, $key, $times] = $argv + [null, null, null, 0];

$cache = new Cache(
    new File(Container::getInstance(), ['path' => $path, 'prefix' => 'probe:']),
    'file',
    new EventDispatcher(new ListenerProvider())
);

for ($i = 0; $i < (int) $times; ++$i) {
    $cache->increment($key);
}
