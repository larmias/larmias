<?php

declare(strict_types=1);

namespace Larmias\Ai\Workflow\Persistence;

/**
 * 运行状态存储是否允许并行分支同时提交。
 *
 * 并行分支共用同一个运行状态存储，只有提交过程不会让出协程（无 I/O）的后端才安全：
 * 带 I/O 的后端会让两个分支在「读控制记录 → 写回」之间交错，后提交者覆盖先提交者的控制记录。
 * 自定义持久化实现该接口并返回 true 后，branch_runner=engine/async 才会接受它。
 */
interface ConcurrentPersistenceInterface
{
    public function supportsConcurrentBranches(): bool;
}
