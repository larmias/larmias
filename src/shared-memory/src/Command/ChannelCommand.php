<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Command;

use Larmias\Contracts\Tcp\ConnectionInterface;
use Larmias\Contracts\Worker\WorkerInterface;
use Larmias\SharedMemory\ConnectionManager;
use Larmias\SharedMemory\Contracts\ChannelInterface;
use Larmias\SharedMemory\Exceptions\CommandException;
use Larmias\SharedMemory\Message\Result;
use Larmias\SharedMemory\StoreManager;
use Throwable;

class ChannelCommand extends Command
{
    /**
     * @var string[]
     */
    protected array $actions = ['subscribe', 'unsubscribe', 'publish', 'channels', 'unsubscribeAll', 'expire', 'ttl'];

    /**
     * @var ChannelInterface
     */
    protected ChannelInterface $channel;

    /**
     * @return void
     * @throws Throwable
     */
    public function initialize(): void
    {
        $this->channel = StoreManager::channel();
    }

    /**
     * @return array
     * @throws Throwable
     */
    public function subscribe(): array
    {
        return [
            'type' => __FUNCTION__,
            'data' => $this->channel->subscribe($this->command->args, $this->getConnection()->getId())
        ];
    }

    /**
     * @return array
     * @throws Throwable
     */
    public function unsubscribe(): array
    {
        return [
            'type' => __FUNCTION__,
            'data' => $this->channel->unsubscribe($this->command->args, $this->getConnection()->getId())
        ];
    }

    /**
     * @return array
     * @throws Throwable
     */
    public function publish(): array
    {
        $channels = $this->command->args[0] ?? null;
        $message = $this->command->args[1] ?? null;
        if ($channels === null || $message === null) {
            throw new CommandException('channel:publish requires channels and message');
        }

        $result = $this->channel->publish($channels);
        $delivered = 0;
        foreach ($result as $item) {
            foreach ($item['id'] as $id) {
                $connection = ConnectionManager::get((int)$id);
                if (!$connection) {
                    continue;
                }
                try {
                    if ($connection->send(Result::build([
                        'type' => 'message',
                        'channel' => $item['channel'],
                        'data' => $message,
                    ])) !== false) {
                        ++$delivered;
                    }
                } catch (Throwable) {
                    // 单个订阅者发送失败不影响其他订阅者
                }
            }
        }

        return [
            'type' => __FUNCTION__,
            'data' => $delivered
        ];
    }

    /**
     * @return array
     * @throws Throwable
     */
    public function channels(): array
    {
        return [
            'type' => __FUNCTION__,
            'data' => $this->channel->channels($this->getConnection()->getId())
        ];
    }

    /**
     * @return array
     * @throws Throwable
     */
    public function unsubscribeAll(): array
    {
        return [
            'type' => __FUNCTION__,
            'data' => $this->channel->unsubscribeAll($this->getConnection()->getId())
        ];
    }

    /**
     * @param string $channel
     * @param int $ttl
     * @return array
     */
    public function expire(string $channel, int $ttl): array
    {
        return [
            'type' => __FUNCTION__,
            'data' => $this->channel->expire($channel, $ttl)
        ];
    }

    /**
     * @param string $channel
     * @return array
     */
    public function ttl(string $channel): array
    {
        return [
            'type' => __FUNCTION__,
            'data' => $this->channel->ttl($channel)
        ];
    }

    /**
     * @param ConnectionInterface $connection
     * @return void
     * @throws Throwable
     */
    public static function onClose(ConnectionInterface $connection): void
    {
        StoreManager::channel()->unsubscribeAll($connection->getId());
    }

    /**
     * @param WorkerInterface $worker
     * @return void
     */
    public static function onTick(WorkerInterface $worker): void
    {
        foreach (StoreManager::getStores('channel') as $channel) {
            if ($channel instanceof ChannelInterface) {
                $channel->purgeExpired();
            }
        }
    }
}