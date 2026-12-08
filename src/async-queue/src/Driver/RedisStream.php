<?php

declare(strict_types=1);

namespace Larmias\AsyncQueue\Driver;

use Larmias\AsyncQueue\Contracts\PollingDriverInterface;
use Larmias\AsyncQueue\Contracts\QueueInfoInterface;
use Larmias\AsyncQueue\Message\QueueInfo;
use Larmias\Contracts\Redis\ConnectionInterface;
use Larmias\Contracts\Redis\RedisFactoryInterface;
use Larmias\AsyncQueue\Contracts\MessageInterface;
use Larmias\AsyncQueue\Exceptions\QueueException;
use Throwable;
use function array_keys;
use function count;
use function Larmias\Support\is_empty;
use function microtime;
use function sprintf;
use function Larmias\Support\throw_unless;

class RedisStream extends QueueDriver implements PollingDriverInterface
{
    private const STAGING_CONSUMER = '__larmias_staging__';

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
        // pop超时时间（秒）
        'timeout' => 1,
        // 消费间隔（秒）
        'timespan' => 1,
        // 队列最大长度
        'maxlength' => 0,
        // 队列最大长度近似模式
        'approximate' => false,
        // 分组
        'group' => 'streamGroup',
        // 消费者
        'consumer' => 'streamConsumer',
        // 失败队列消费者
        'fal_consumer' => 'streamFailConsumer',
    ];

    /**
     * @var ConnectionInterface
     */
    protected ConnectionInterface $redis;

    /**
     * @var array
     */
    protected array $initGroup = [];

    /**
     * @var string
     */
    protected string $group;

    /**
     * @var string
     */
    protected string $consumer;

    /**
     * @var string
     */
    protected string $failConsumer;

    /**
     * @param RedisFactoryInterface $factory
     * @return void
     */
    public function initialize(RedisFactoryInterface $factory): void
    {
        $this->redis = $factory->get($this->config['redis_name']);
        $this->group = $this->config['group'];
        $this->consumer = $this->config['consumer'];
        $this->failConsumer = $this->config['fal_consumer'];
        if (in_array(self::STAGING_CONSUMER, [$this->consumer, $this->failConsumer], true)) {
            throw new QueueException('Reserved Stream consumer name: ' . self::STAGING_CONSUMER);
        }
    }

    /**
     * @param MessageInterface $message
     * @param int $delay
     * @return MessageInterface
     * @throws Throwable
     */
    public function push(MessageInterface $message, int $delay = 0): MessageInterface
    {
        $message->setAttempts($message->getAttempts() + 1);
        $data = [
            'message' => $this->packer->pack($message),
            'delay' => $delay,
            'timestamp' => microtime(true),
        ];
        $id = is_empty($message->getMessageId()) ? '*' : $message->getMessageId();
        $messageId = $this->redis->xAdd(
            $this->getQueueKey($message->getQueue()),
            $id,
            $data,
            (int)($this->config['maxlength'] ?? 0),
            (bool)($this->config['approximate'] ?? false)
        );
        throw_unless($messageId, QueueException::class, $this->redis->getLastError() ?: 'Queue push failed.');
        $message->setMessageId($messageId);
        return $message;
    }

    public function consumeAvailable(?string $queue = null): bool
    {
        return $this->handleMessage($this->pop(0, $queue));
    }

    public function pop(float $timeout = 0, ?string $queue = null): ?MessageInterface
    {
        $this->prepareGroup($queue);
        $queueKey = $this->getQueueKey($queue);

        // 所有进程共享暂存消费者。进程在阻塞读取后退出时，下一次领取会接管其 PEL。
        $result = $this->readAvailable($queueKey);
        if ($result[0] === 'idle') {
            $wait = $timeout;
            if (isset($result[1])) {
                $wait = min($wait, max(0.0, (float)$result[1] - microtime(true)));
            }
            $block = $wait > 0 ? (int)ceil($wait * 1000) : null;
            $read = $this->redis->xReadGroup($this->group, self::STAGING_CONSUMER, [$queueKey => '>'], 1, $block);
            if (!$read && !isset($result[1])) {
                return null;
            }
            $result = $this->readAvailable($queueKey);
        }
        return $result[0] === 'message' ? $this->unpack($queueKey, $result[1], $result[2]) : null;
    }

    private function delayedKey(string $queueKey): string
    {
        return $queueKey . ':stream-delay:' . $this->group;
    }

    /** @return array 消息、已登记延时，或空闲时最近的到期时间。 */
    private function readAvailable(string $queueKey): array
    {
        $script = <<<'LUA'
redis.replicate_commands()
local first = redis.call('ZRANGE', KEYS[2], 0, 0, 'WITHSCORES')
local entry
local due = first[2] and tonumber(first[2]) <= tonumber(ARGV[3])
if due then
    entry = redis.call('XCLAIM', KEYS[1], ARGV[1], ARGV[2], 0, first[1])[1]
    redis.call('ZREM', KEYS[2], first[1])
    if not entry then
        redis.call('XACK', KEYS[1], ARGV[1], first[1])
        return {'skipped'}
    end
else
    local pending = redis.call('XPENDING', KEYS[1], ARGV[1], '-', '+', 1, ARGV[4])
    if not pending[1] then return {'idle', first[2]} end
    local id = pending[1][1]
    entry = redis.call('XCLAIM', KEYS[1], ARGV[1], ARGV[2], 0, id)[1]
    if not entry then
        redis.call('XACK', KEYS[1], ARGV[1], id)
        return {'skipped'}
    end
end
local fields = {}
for i = 1, #entry[2], 2 do fields[entry[2][i]] = entry[2][i+1] end
local delay = tonumber(fields.delay) or 0
local expires = (tonumber(fields.timestamp) or 0) + delay
if not due and fields.message and delay > 0 and expires > tonumber(ARGV[3]) then
    redis.call('ZADD', KEYS[2], expires, entry[1])
    return {'scheduled'}
end
return {'message', entry[1], fields.message or ''}
LUA;
        $result = $this->redis->eval($script, [
            $queueKey, $this->delayedKey($queueKey), $this->group, $this->consumer, microtime(true), self::STAGING_CONSUMER,
        ], 2);
        throw_unless(is_array($result), QueueException::class, 'Unable to read Stream queue.');
        return $result;
    }

    private function unpack(string $queueKey, string $messageId, string $payload): ?MessageInterface
    {
        try {
            /** @var MessageInterface $message */
            $message = $this->packer->unpack($payload);
        } catch (Throwable $e) {
            $this->logger?->error('队列消息解析失败: ' . $e->getMessage());
            $message = null;
        }

        if (!$message instanceof MessageInterface) {
            $this->redis->xAck($queueKey, $this->group, [$messageId]);
            $this->logger?->error('无法解析队列消息，已丢弃: ' . $messageId);
            return null;
        }

        $message->setMessageId($messageId);
        return $message;
    }

    /**
     * @param MessageInterface $message
     * @return bool
     */
    public function ack(MessageInterface $message): bool
    {
        $result = $this->redis->xAck($this->getQueueKey($message->getQueue()), $this->group, [$message->getMessageId()]);
        return (int)$result > 0;
    }

    /**
     * @param MessageInterface $message
     * @return bool
     * @throws Throwable
     */
    public function fail(MessageInterface $message): bool
    {
        $queueKey = $this->getQueueKey($message->getQueue());
        // 把消息的 PEL 所有权转移给失败消费者，便于后续 reload。
        $result = $this->redis->xClaim($queueKey, $this->group, $this->failConsumer, 0, [$message->getMessageId()], [
            'IDLE' => 0,
            'JUSTID' => true,
        ]);
        return !empty($result);
    }

    /**
     * @param MessageInterface $message
     * @return bool
     */
    public function delete(MessageInterface $message): bool
    {
        $queueKey = $this->getQueueKey($message->getQueue());
        $result = $this->redis->xDel($queueKey, [$message->getMessageId()]);
        $this->redis->zRem($this->delayedKey($queueKey), $message->getMessageId());
        // 同时清理 PEL，避免已删除消息残留在待确认列表中。
        $this->redis->xAck($queueKey, $this->group, [$message->getMessageId()]);
        return (int)$result > 0;
    }

    /**
     * Stream 的 waiting 与 pending 消息共用同一个 key，无法按类型单独删除，
     * 这里只清理失败消费者 PEL 中的消息，其它类型直接报错避免误删整条流。
     *
     * @param string|null $queue
     * @param string|null $type
     * @return bool
     */
    public function flush(?string $queue = null, ?string $type = null): bool
    {
        if ($type !== null && $type !== 'failed') {
            throw new QueueException(sprintf('Stream 队列不支持清理 [%s] 类型。', $type));
        }

        $queueKey = $this->getQueueKey($queue);
        $total = 0;

        while (true) {
            // '0' 表示读取失败消费者 PEL 内已投递未确认的消息
            $result = $this->redis->xReadGroup($this->group, $this->failConsumer, [$queueKey => '0'], 100);

            if (!$result || empty($result[$queueKey])) {
                break;
            }

            $ids = array_keys($result[$queueKey]);

            if ($ids === [] || !$this->redis->xAck($queueKey, $this->group, $ids)) {
                break;
            }

            $this->redis->xDel($queueKey, $ids);
            $total += count($ids);
        }

        return $total > 0;
    }

    /**
     * @param string|null $queue
     * @return QueueInfoInterface
     */
    public function info(?string $queue = null): QueueInfoInterface
    {
        $key = $this->getQueueKey($queue);
        if (!$this->redis->exists($key)) {
            return QueueInfo::fromArray([]);
        }
        $result = ['waiting' => (int)$this->redis->xLen($key)];
        foreach ($this->redis->xInfo('GROUPS', $key) ?: [] as $group) {
            if ($group['name'] !== $this->group) {
                continue;
            }
            $result['waiting'] = $group['lag'] ?? $this->countUndelivered($key, $group['last-delivered-id']);
            $pending = $this->redis->xPending($key, $this->group);
            foreach ($pending[3] ?? [] as [$consumer, $count]) {
                if ($consumer === $this->failConsumer) {
                    $result['failed'] = (int)$count;
                    break;
                }
            }
            $result['delayed'] = (int)$this->redis->zCard($this->delayedKey($key));
            $result['processing'] = max(0, (int)($pending[0] ?? 0) - ($result['failed'] ?? 0) - $result['delayed']);
            break;
        }
        return QueueInfo::fromArray($result);
    }

    /** Redis 5/6 的 XINFO GROUPS 没有 lag；分页读取以限制内存占用。 */
    private function countUndelivered(string $key, string $cursor): int
    {
        $total = 0;
        do {
            $entries = $this->redis->xRange($key, $cursor, '+', 101) ?: [];
            unset($entries[$cursor]);
            $total += count($entries);
            $cursor = array_key_last($entries);
        } while (count($entries) >= 100 && $cursor !== null);

        return $total;
    }

    /**
     * @param string|null $queue
     * @return int
     */
    public function reloadTimeoutMessage(?string $queue = null): int
    {
        return 0;
    }

    /**
     * @param string|null $queue
     * @return int
     */
    public function reloadFailMessage(?string $queue = null): int
    {
        $queueKey = $this->getQueueKey($queue);
        $total = 0;
        while (true) {
            // 从失败消费者的 PEL 中读取消息（'0' 表示读取 PEL 内所有已投递未确认的消息）
            $result = $this->redis->xReadGroup($this->group, $this->failConsumer, [$queueKey => '0'], 100);
            if (!$result || empty($result[$queueKey])) {
                break;
            }
            foreach ($result[$queueKey] as $messageId => $data) {
                $newId = $this->requeue($queueKey, $messageId, $this->failConsumer, $data ?? []);
                if ($newId === false) {
                    $this->logger?->error('Stream 消息重载失败: ' . $messageId);
                    return $total;
                }
                if (is_string($newId)) {
                    ++$total;
                }
            }
        }
        return $total;
    }

    public function retry(MessageInterface $message, int $delay = 0): ?MessageInterface
    {
        $next = clone $message;
        $next->setMessageId('');
        $next->setAttempts($message->getAttempts() + 1);
        $id = $this->requeue($this->getQueueKey($message->getQueue()), $message->getMessageId(), $this->consumer, [
            'message' => $this->packer->pack($next),
            'delay' => $delay,
            'timestamp' => microtime(true),
        ]);

        return is_string($id) ? $next->setMessageId($id) : null;
    }

    /** 校验未确认记录的归属、追加新消息并确认原记录，在 Redis 内一次执行。 */
    private function requeue(string $key, string $id, string $owner, array $fields): string|int|false
    {
        $script = <<<'LUA'
local pending = redis.call('XPENDING', KEYS[1], ARGV[1], ARGV[2], ARGV[2], 1)
if not pending[1] or pending[1][2] ~= ARGV[3] then
    return 0
end
if #ARGV == 5 then
    redis.call('XACK', KEYS[1], ARGV[1], ARGV[2])
    return 0
end
local args = {KEYS[1]}
if tonumber(ARGV[4]) > 0 then
    table.insert(args, 'MAXLEN')
    if ARGV[5] == '1' then table.insert(args, '~') end
    table.insert(args, ARGV[4])
end
table.insert(args, '*')
for i = 6, #ARGV do table.insert(args, ARGV[i]) end
local newId = redis.call('XADD', unpack(args))
redis.call('XACK', KEYS[1], ARGV[1], ARGV[2])
return newId
LUA;
        $args = [$key, $this->group, $id, $owner, $this->config['maxlength'], (int)$this->config['approximate']];
        foreach ($fields as $name => $value) {
            $args[] = $name;
            $args[] = $value;
        }
        return $this->redis->eval($script, $args, 1);
    }

    /**
     * @param string|null $name
     * @return void
     */
    protected function prepareGroup(?string $name = null): void
    {
        $queue = $this->getQueueKey($name);
        $name = $name ?: ($this->config['name'] ?? 'default');
        if (isset($this->initGroup[$name])) {
            return;
        }
        if (!$this->redis->xGroup('CREATE', $queue, $this->group, '0', true)) {
            $groups = $this->redis->xInfo('GROUPS', $queue) ?: [];
            if (!in_array($this->group, array_column($groups, 'name'), true)) {
                throw new QueueException('Unable to initialize Stream group: ' . $this->group);
            }
        }
        $this->initGroup[$name] = true;
    }
}
