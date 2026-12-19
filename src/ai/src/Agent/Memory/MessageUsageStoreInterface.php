<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Memory;

/**
 * 可选接口：会话存储直接聚合线程累计用量，避免上层为统计加载全部历史消息.
 */
interface MessageUsageStoreInterface
{
    /**
     * @return array{input: int, output: int, cached: int, reasoning: int, total: int, messages: int}
     */
    public function usage(string $threadId): array;
}
