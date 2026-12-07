<?php

declare(strict_types=1);

namespace Larmias\Contracts\Cache;

/** A missing string is represented by null. Storage failures must throw. */
interface AtomicStringStoreInterface
{
    public function readAtomic(string $key): ?string;

    /** Compare the full value byte-for-byte. Null replacement deletes the key; zero TTL is persistent. */
    public function compareAndSwap(string $key, ?string $expected, ?string $replacement, int $ttl): bool;
}
