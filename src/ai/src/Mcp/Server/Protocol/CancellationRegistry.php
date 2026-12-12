<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Protocol;

use function array_key_first;
use function count;

/**
 * 按 session + requestId 维护取消标记。
 *
 * D2 为单 worker 内存实现；跨 worker 取消需要额外的共享存储。
 */
class CancellationRegistry
{
    /**
     * 已结束请求的标识上限，超出后丢弃最早的记录。
     */
    protected const MAX_COMPLETED = 1024;

    /**
     * @var array<string, CancellationToken>
     */
    protected array $tokens = [];

    /**
     * 已经结束过的请求键，用来丢弃迟到的取消通知。
     *
     * @var array<string, true>
     */
    protected array $completed = [];

    /**
     * 请求开始时取标记；键被复用时按新请求处理，丢掉上一轮的结束记录。
     */
    public function token(string $key): CancellationToken
    {
        unset($this->completed[$key]);

        return $this->tokens[$key] ??= new CancellationToken();
    }

    public function cancel(string $key): void
    {
        // 请求已结束时到达的取消属于迟到通知，不能留给复用同一 id 的下一个请求
        if (isset($this->completed[$key])) {
            return;
        }

        // 取消通知可能先于匹配请求到达，这里先建 token，请求结束时会 forget
        $this->token($key)->cancel();
    }

    public function forget(string $key): void
    {
        unset($this->tokens[$key]);

        $this->completed[$key] = true;

        while (count($this->completed) > self::MAX_COMPLETED) {
            unset($this->completed[array_key_first($this->completed)]);
        }
    }
}
