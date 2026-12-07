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
}