<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Protocol;

use function array_key_first;
use function count;
use function microtime;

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
     * 取消先于请求到达时预建的 token 上限，超出后丢弃最早的一条.
     */
    protected const MAX_EARLY = 256;

    /**
     * 预建 token 的存活秒数，期间没有匹配请求到达就回收.
     */
    protected const EARLY_TTL = 30.0;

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
     * 尚未被请求认领的预建 token：key => 创建时间.
     *
     * @var array<string, float>
     */
    protected array $early = [];

    /**
     * 请求开始时取标记；键被复用时按新请求处理，丢掉上一轮的结束记录。
     */
    public function token(string $key): CancellationToken
    {
        unset($this->completed[$key], $this->early[$key]);

        return $this->tokens[$key] ??= new CancellationToken();
    }

    public function cancel(string $key): void
    {
        // 请求已结束时到达的取消属于迟到通知，不能留给复用同一 id 的下一个请求
        if (isset($this->completed[$key])) {
            return;
        }

        if (isset($this->tokens[$key])) {
            $this->tokens[$key]->cancel();

            return;
        }

        // 取消通知可能先于匹配请求到达，这里先建 token，请求结束时会 forget
        $this->pruneEarly();

        while (count($this->early) >= self::MAX_EARLY) {
            $oldest = (string) array_key_first($this->early);
            unset($this->early[$oldest], $this->tokens[$oldest]);
        }

        $this->tokens[$key] = new CancellationToken();
        $this->tokens[$key]->cancel();
        $this->early[$key] = microtime(true);
    }

    public function forget(string $key): void
    {
        unset($this->tokens[$key], $this->early[$key]);

        $this->completed[$key] = true;

        while (count($this->completed) > self::MAX_COMPLETED) {
            unset($this->completed[array_key_first($this->completed)]);
        }
    }

    /**
     * 回收超过存活时间仍未被请求认领的预建 token.
     */
    protected function pruneEarly(): void
    {
        $deadline = microtime(true) - self::EARLY_TTL;

        foreach ($this->early as $key => $createdAt) {
            if ($createdAt <= $deadline) {
                unset($this->early[$key], $this->tokens[$key]);
            }
        }
    }
}
