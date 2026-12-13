<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole\Concerns;

use Swoole\Atomic;
use function class_exists;

/**
 * 连接 ID 生成器。
 *
 * 优先使用 Swoole\Atomic（多 worker 间共享计数）；当前 Swoole 构建不提供该特性时，
 * 退回进程内静态自增。后者只能保证单进程内递增且唯一，不做跨 worker 保证。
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
