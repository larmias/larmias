<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Client\Command;

use Larmias\SharedMemory\Client\Connection;
use Throwable;

/**
 * @mixin Connection
 */
trait Channel
{
    /**
     * @param string|array $channels
     * @param string $message
     * @return bool
     * @throws Throwable
     */
    public function publish(string|array $channels, string $message): bool
    {
        $result = $this->command('channel:publish', [$channels, $message]);
        return $result && $result->success;
    }

    /**
     * @param string $channel
     * @param int $ttl
     * @return bool
     * @throws Throwable
     */
    public function channelExpire(string $channel, int $ttl): bool
    {
        $result = $this->command('channel:expire', [$channel, $ttl]);
        return $result && $result->success && (bool)$this->payload($result);
    }

    /**
     * @param string $channel
     * @return int|null
     * @throws Throwable
     */
    public function channelTtl(string $channel): ?int
    {
        $result = $this->command('channel:ttl', [$channel]);
        return $result && $result->success ? (int)$this->payload($result) : null;
    }
}