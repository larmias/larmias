<?php

declare(strict_types=1);

namespace Larmias\SharedMemory;

use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\Sync\LockerInterface as CoLockerInterface;
use Larmias\SharedMemory\Contracts\LockerInterface;
use Closure;

class Locker implements LockerInterface
{
    /**
     * 当前执行上下文的锁重入深度
     * @var string
     */
    public const DEPTH_KEY = 'shared_memory.locker.depth';

    /**
     * @param ContextInterface $context
     * @param CoLockerInterface $coLocker
     * @param CoroutineInterface $coroutine
     */
    public function __construct(
        protected ContextInterface $context,
        protected CoLockerInterface $coLocker,
        protected CoroutineInterface $coroutine
    )
    {
    }

    /**
     * @param Closure $handler
     * @return mixed
     */
    public function tryLock(Closure $handler): mixed
    {
        if (! $this->coroutine->isTrueAsync()) {
            return $handler();
        }

        $depth = (int)$this->context->get(self::DEPTH_KEY, 0);
        if ($depth > 0) {
            $this->context->set(self::DEPTH_KEY, $depth + 1);
            try {
                return $handler();
            } finally {
                $this->context->set(self::DEPTH_KEY, $depth);
            }
        }

        $this->coLocker->lock();
        $this->context->set(self::DEPTH_KEY, 1);
        try {
            return $handler();
        } finally {
            $this->context->set(self::DEPTH_KEY, 0);
            $this->coLocker->unlock();
        }
    }
}