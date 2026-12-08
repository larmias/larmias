<?php

declare(strict_types=1);

namespace Larmias\AsyncQueue\Facade;

use Larmias\AsyncQueue\Contracts\MessageInterface;
use Larmias\AsyncQueue\Contracts\QueueDriverInterface;
use Larmias\AsyncQueue\Contracts\QueueInterface;
use Larmias\Facade\AbstractFacade;

/**
 * @method static MessageInterface push(string $handler, array $data = [], int $delay = 0, ?string $queue = null, int $maxAttempts = 0)
 * @method static QueueDriverInterface driver(string|null $name = null)
 */
class Queue extends AbstractFacade
{
    public static function getFacadeAccessor(): string|object
    {
        return QueueInterface::class;
    }
}