<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Contracts;

interface QueueInterface
{
    /**
     * 最大投递尝试次数
     * @var int
     */
    public const MAX_ATTEMPTS = 3;

    /**
     * @param string $key
     * @param string $data
     * @return bool
     */
    public function enqueue(string $key, string $data): bool;

    /**
     * @param string $key
     * @return string|null
     */
    public function dequeue(string $key): ?string;

    /**
     * @param string $key
     * @return bool
     */
    public function isEmpty(string $key): bool;

    /**
     * @param string $key
     * @return int
     */
    public function count(string $key): int;

    /**
     * 设置队列过期时间（秒），ttl <= 0 时删除队列
     * @param string $key
     * @param int $ttl
     * @return bool
     */
    public function expire(string $key, int $ttl): bool;

    /**
     * 返回剩余生存时间：-2 不存在，-1 无过期时间，其余为剩余秒数
     * @param string $key
     * @return int
     */
    public function ttl(string $key): int;

    /**
     * 清理所有已过期队列
     * @return void
     */
    public function purgeExpired(): void;

    /**
     * 添加消费者
     * @param string $key
     * @param int $id
     * @return bool
     */
    public function addConsumer(string $key, int $id): bool;

    /**
     * 删除消费者
     * @param string $key
     * @param int|null $id
     * @return bool
     */
    public function delConsumer(string $key, ?int $id = null): bool;

    /**
     * 是否存在该消费者
     * @param string $key
     * @param int|null $id
     * @return bool
     */
    public function hasConsumer(string $key, ?int $id = null): bool;

    /**
     * 消费者调度
     * @param string $key
     * @return int|false
     */
    public function dispatchConsumer(string $key): int|false;

    /**
     * 删除消费者监听
     * @param int $id
     * @return bool
     */
    public function unWatch(int $id): bool;

    /**
     * 记录一条投递中的消息，返回投递 token
     * @param string $key
     * @param string $data
     * @return string
     */
    public function addInFlight(string $key, string $data): string;

    /**
     * 确认消息已消费
     * @param string $token
     * @return bool
     */
    public function ack(string $token): bool;

    /**
     * 拒绝消息并重新入队，返回所属队列名
     * @param string $token
     * @return string|null
     */
    public function nack(string $token): ?string;

    /**
     * 移除投递记录但不重新入队（发送失败时使用）
     * @param string $token
     * @return bool
     */
    public function dropInFlight(string $token): bool;

    /**
     * 重新入队超时未确认的消息，返回涉及的队列名
     * @return array
     */
    public function recoverExpired(): array;

    /**
     * 停机前把全部投递中的消息重新入队，返回涉及的队列名
     * @return array
     */
    public function requeueAllInFlight(): array;

    /**
     * 记录一次投递尝试并返回累计次数
     * @param string $key
     * @param string $data
     * @return int
     */
    public function addAttempt(string $key, string $data): int;

    /**
     * 达到最大重试次数，进入死信列表
     * @param string $key
     * @param string $data
     * @return void
     */
    public function fail(string $key, string $data): void;

    /**
     * @param string $key
     * @return array
     */
    public function failed(string $key): array;

    /**
     * @param string $key
     * @return bool
     */
    public function clearFailed(string $key): bool;
}