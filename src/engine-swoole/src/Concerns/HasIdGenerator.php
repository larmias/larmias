<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole\Concerns;

use Swoole\Atomic;
use function class_exists;

/**
 * 连接 ID 生成器。
 */
trait HasIdGenerator
{
    /**
     * @var Atomic|null
     */
    protected ?Atomic $idGenerator = null;

    /**
     * 无 Atomic 时的进程内自增序列
     * @var int
     */
    protected static int $idSequence = 0;

    /**
     * @return void
     */
    public function initIdGenerator(): void
    {
        $this->idGenerator = class_exists(Atomic::class) ? new Atomic() : null;
    }

    /**
     * @return int
     */
    public function generateId(): int
    {
        if ($this->idGenerator !== null) {
            return $this->idGenerator->add();
        }

        return ++static::$idSequence;
    }
}
