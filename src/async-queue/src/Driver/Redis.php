<?php

declare(strict_types=1);

namespace Larmias\AsyncQueue\Driver;

use Larmias\AsyncQueue\Contracts\PollingDriverInterface;
use Larmias\AsyncQueue\Contracts\QueueInfoInterface;
use Larmias\AsyncQueue\Contracts\MessageInterface;
use Larmias\AsyncQueue\Exceptions\QueueException;
use Larmias\AsyncQueue\Message\QueueInfo;
use Larmias\Contracts\Redis\ConnectionInterface;
use Larmias\Contracts\Redis\RedisFactoryInterface;
use Larmias\Stringable\Str;
use Throwable;
use function time;
use function in_array;
use function Larmias\Support\throw_unless;

class Redis extends QueueDriver implements PollingDriverInterface
{
    /**
     * @var array
     */
    protected array $config = [
        // redis name
        'redis_name' => 'default',
        // 键前缀
        'prefix' => 'queues:',
        // 队列名称
        'name' => 'default',
        // 任务处理超时时间（秒），大于 0 时消息会进入 reserved 集合用于超时检测
        'handle_timeout' => 60,
        // pop超时时间（秒）
        'timeout' => 1,
        // 消费间隔（秒）
        'timespan' => 1,
    ];

    /**
     * @var ConnectionInterface
     */
    protected ConnectionInterface $redis;

    /**
     * @param RedisFactoryInterface $factory
     * @return void
     */
    public function initialize(RedisFactoryInterface $factory): void
    {
        $this->redis = $factory->get($this->config['redis_name']);
    }

    /**
     * @param MessageInterface $message
     * @param int $delay
     * @return MessageInterface
     * @throws Throwable
     */
    public function push(MessageInterface $message, int $delay = 0): MessageInterface
    {
        if (empty($message->getMessageId())) {
            $message->setMessageId(Str::random(32));
        }
        $message->setAttempts($message->getAttempts() + 1);
        $data = $this->packer->pack($message);
        $queue = $message->getQueue();
        // zAdd 在成员已存在时返回 0，这是正常结果，只有返回 false 才代表失败。
        $result = $delay > 0 ? $this->redis->zAdd($this->getDelayed($queue), time() + $delay, $data) : $this->redis->lPush($this->getWaiting($queue), $data);
        throw_unless($result !== false, QueueException::class, $this->redis->getLastError() ?: 'Queue push failed.');
        return $message;
    }

    /**
     * @param float $timeout
     * @param string|null $queue
     * @return MessageInterface|null
     */
    public function pop(float $timeout = 0, ?string $queue = null): ?MessageInterface
    {
        return $this->popMessage($queue, $timeout > 0 ? (int)ceil($timeout) : 0);
    }

    public function consumeAvailable(?string $queue = null): bool
    {
        return $this->handleMessage($this->popMessage($queue, null));
    }

    private function popMessage(?string $queue, ?int $timeout): ?MessageInterface
    {
        $this->move($this->getDelayed($queue), $this->getWaiting($queue));
        $this->move($this->getReserved($queue), $this->getTimeout($queue));
        $waiting = $this->getWaiting($queue);
        $processing = $this->getQueueKey($queue) . ':processing';
        $reserved = $this->getReserved($queue);
        $handleTimeout = (int)$this->config['handle_timeout'];
        $lease = $handleTimeout > 0 ? $handleTimeout : 60;
        $data = $this->reserve($processing, $waiting, $reserved, $lease);
        if ($data === null && $timeout !== null && is_string($this->redis->brPoplPush($waiting, $processing, $timeout))) {
            $data = $this->reserve($processing, $waiting, $reserved, $lease);
        }
        if ($data === null) {
            return null;
        }

        try {
            $message = $this->packer->unpack($data);
        } catch (Throwable $e) {
            $this->logger?->error('队列消息解析失败: ' . $e->getMessage());
            $message = null;
        }

        if (!$message instanceof MessageInterface) {
            throw_unless($this->transfer($queue, $data, $this->getFailed($queue), $data, 0, true),
                QueueException::class, 'Unable to quarantine invalid queue message.');
            $this->logger?->error('无法解析队列消息，已移入 failed 队列。');

            return null;
        }

        if ($handleTimeout <= 0 && !$this->redis->zRem($reserved, $data)) {
            return null;
        }

        return $message;
    }

    /**
     * 确认消费成功。
     *
     * 处理期间可能被超时检测搬到 timeout 队列，这里仍要把它清掉并视为成功，
     * 否则消息既不会被重试也会残留一条超时记录。
     *
     * @param MessageInterface $message
     * @return bool
     */
    public function ack(MessageInterface $message): bool
    {
        $data = $this->packer->pack($message);
        $queue = $message->getQueue();

        if ((int)$this->redis->zRem($this->getReserved($queue), $data) > 0) {
            return true;
        }

        if ((int)$this->redis->lRem($this->getTimeout($queue), $data, 1) > 0) {
            return true;
        }

        // 关闭处理超时后，反序列化成功即释放预留记录。
        return (int)($this->config['handle_timeout'] ?? 0) <= 0;
    }

    /**
     * 标记消费失败并把消息移入 failed 队列。
     *
     * @param MessageInterface $message
     * @return bool
     */
    public function fail(MessageInterface $message): bool
    {
        $data = $this->packer->pack($message);
        $queue = $message->getQueue();
        return $this->transfer($queue, $data, $this->getFailed($queue), $data);
    }

    public function retry(MessageInterface $message, int $delay = 0): ?MessageInterface
    {
        $next = clone $message;
        $next->setMessageId(Str::random(32));
        $next->setAttempts($message->getAttempts() + 1);
        $queue = $message->getQueue();
        $destination = $delay > 0 ? $this->getDelayed($queue) : $this->getWaiting($queue);
        $score = $delay > 0 ? time() + $delay : 0;

        return $this->transfer($queue, $this->packer->pack($message), $destination, $this->packer->pack($next), $score) ? $next : null;
    }

    private function transfer(?string $queue, string $original, string $destination, string $payload, int $score = 0, bool $requireSource = false): bool
    {
        $script = <<<'LUA'
local reserved = redis.call('ZSCORE', KEYS[1], ARGV[1])
local timedOut = false
if not reserved then
    for _, value in ipairs(redis.call('LRANGE', KEYS[2], 0, -1)) do
        if value == ARGV[1] then
            timedOut = true
            break
        end
    end
end
if not reserved and not timedOut and ARGV[4] == '1' then
    return 0
end
if tonumber(ARGV[3]) > 0 then
    redis.call('ZADD', KEYS[3], ARGV[3], ARGV[2])
else
    redis.call('LPUSH', KEYS[3], ARGV[2])
end
if reserved then
    redis.call('ZREM', KEYS[1], ARGV[1])
elseif timedOut then
    redis.call('LREM', KEYS[2], 1, ARGV[1])
end
return 1
LUA;
        return (bool)$this->redis->eval($script, [
            $this->getReserved($queue), $this->getTimeout($queue), $destination,
            $original, $payload, $score, (int)($requireSource || $this->config['handle_timeout'] > 0),
        ], 3);
    }

    /**
     * 从队列中彻底删除一条消息。
     *
     * @param MessageInterface $message
     * @return bool
     */
    public function delete(MessageInterface $message): bool
    {
        $data = $this->packer->pack($message);
        $queue = $message->getQueue();

        if ((int)$this->redis->zRem($this->getReserved($queue), $data) > 0) {
            return true;
        }

        if ((int)$this->redis->lRem($this->getTimeout($queue), $data, 1) > 0) {
            return true;
        }

        // 关闭处理超时时，也可取消尚未领取的任务。
        if ((int)($this->config['handle_timeout'] ?? 0) <= 0) {
            return (int)$this->redis->lRem($this->getWaiting($queue), $data, 1) > 0
                || (int)$this->redis->lRem($this->getQueueKey($queue) . ':processing', $data, 1) > 0;
        }

        return false;
    }

    /**
     * @param string|null $queue
     * @param string|null $type
     * @return bool
     */
    public function flush(?string $queue = null, ?string $type = null): bool
    {
        if ($type) {
            if (!in_array($type, ['waiting', 'reserved', 'delayed', 'failed', 'timeout'])) {
                throw new QueueException(sprintf('Queue %s is not supported.', $type));
            }
            $channel = $this->getQueueKey($queue) . ':' . $type;
            if ($type === 'waiting') {
                return (bool)$this->redis->del($channel, $this->getQueueKey($queue) . ':processing');
            }
        } else {
            $channel = $this->getFailed($queue);
        }

        return (bool)$this->redis->del($channel);
    }

    /**
     * @param string|null $queue
     * @return QueueInfoInterface
     */
    public function info(?string $queue = null): QueueInfoInterface
    {
        return QueueInfo::fromArray([
            'waiting' => $this->redis->lLen($this->getWaiting($queue)) + $this->redis->lLen($this->getQueueKey($queue) . ':processing'),
            'processing' => $this->redis->zCard($this->getReserved($queue)),
            'delayed' => $this->redis->zCard($this->getDelayed($queue)),
            'failed' => $this->redis->lLen($this->getFailed($queue)),
            'timeout' => $this->redis->lLen($this->getTimeout($queue)),
        ]);
    }

    /**
     * @param string|null $queue
     * @return int
     */
    public function reloadFailMessage(?string $queue = null): int
    {
        return $this->reloadMessage($queue, 'failed');
    }

    /**
     * @param string|null $queue
     * @return int
     */
    public function reloadTimeoutMessage(?string $queue = null): int
    {
        return $this->reloadMessage($queue, 'timeout');
    }

    /**
     * @param string|null $queue
     * @param string|null $type
     * @return int
     */
    protected function reloadMessage(?string $queue = null, ?string $type = null): int
    {
        if (!in_array($type, ['failed', 'timeout'])) {
            throw new QueueException(sprintf('Queue %s is not supported.', $type));
        }
        $channel = $this->getQueueKey($queue) . ':' . $type;
        $num = 0;
        while (is_string($this->redis->rpoplpush($channel, $this->getWaiting($queue)))) {
            ++$num;
        }
        return $num;
    }

    /**
     * @param string $from
     * @param string $to
     * @return void
     */
    protected function move(string $from, string $to): void
    {
        $script = <<<'LUA'
local jobs = redis.call('ZRANGEBYSCORE', KEYS[1], '-inf', ARGV[1], 'LIMIT', 0, 100)
for _, job in ipairs(jobs) do
    redis.call('LPUSH', KEYS[2], job)
    redis.call('ZREM', KEYS[1], job)
end
return #jobs
LUA;
        $result = $this->redis->eval($script, [$from, $to, time()], 2);
        throw_unless($result !== false, QueueException::class, 'Unable to move expired queue messages.');
    }

    /** 阻塞唤醒后的消息优先领取。进程中断时，后续消费者可从同一个列表继续。 */
    private function reserve(string $processing, string $waiting, string $reserved, int $lease): ?string
    {
        $script = <<<'LUA'
for i = 1, 2 do
    local job = redis.call('LINDEX', KEYS[i], -1)
    if job then
        redis.call('ZADD', KEYS[3], ARGV[1], job)
        redis.call('RPOP', KEYS[i])
        return job
    end
end
return 0
LUA;
        $result = $this->redis->eval($script, [$processing, $waiting, $reserved, time() + $lease], 3);
        throw_unless($result !== false, QueueException::class, 'Unable to reserve queue message.');
        return is_string($result) ? $result : null;
    }

    protected function getWaiting(?string $name): string
    {
        return $this->getQueueKey($name) . ':waiting';
    }

    protected function getReserved(?string $name): string
    {
        return $this->getQueueKey($name) . ':reserved';
    }

    protected function getDelayed(?string $name): string
    {
        return $this->getQueueKey($name) . ':delayed';
    }

    protected function getTimeout(?string $name): string
    {
        return $this->getQueueKey($name) . ':timeout';
    }

    public function getFailed(?string $name): string
    {
        return $this->getQueueKey($name) . ':failed';
    }
}
