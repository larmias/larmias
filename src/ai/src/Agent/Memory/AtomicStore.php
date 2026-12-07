<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Memory;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Cache\Cache;
use Larmias\Contracts\Cache\AtomicStringStoreInterface;
use Larmias\Contracts\CacheInterface;

final class AtomicStore
{
    public static function from(CacheInterface $cache): AtomicStringStoreInterface
    {
        $store = $cache instanceof Cache ? $cache->driver() : $cache;
        if (! $store instanceof AtomicStringStoreInterface) {
            throw new AiException('AI cache storage requires atomic string compare-and-swap support.');
        }
        return $store;
    }
}
