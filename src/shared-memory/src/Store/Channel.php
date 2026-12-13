<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Store;

use Larmias\SharedMemory\Contracts\ChannelInterface;
use Larmias\SharedMemory\Exceptions\ServerException;
use function array_filter;
use function array_keys;
use function count;
use function max;
use function sprintf;
use function strlen;
use function time;

class Channel implements ChannelInterface
{
    /**
     * 最大频道数量
     * @var int
     */
    public const MAX_CHANNELS = 10000;

    /**
     * 频道名最大长度
     * @var int
     */
    public const MAX_CHANNEL_NAME_LENGTH = 64;

    /**
     * @var array
     */
    protected array $channels = [];

    /**
     * @var array<string, int>
     */
    protected array $expire = [];

    /**
     * @param string|array $channels
     * @param int $id
     * @return array
     */
    public function subscribe(string|array $channels, int $id): array
    {
        foreach ((array)$channels as $name) {
            $name = (string)$name;
            if ($name === '' || strlen($name) > self::MAX_CHANNEL_NAME_LENGTH) {
                throw new ServerException(sprintf('Invalid channel name, max length: %d', self::MAX_CHANNEL_NAME_LENGTH));
            }
            $this->checkExpired($name);
            if (!isset($this->channels[$name]) && count($this->channels) >= self::MAX_CHANNELS) {
                throw new ServerException(sprintf('Channel store is full, max channels: %d', self::MAX_CHANNELS));
            }
            $this->channels[$name][$id] = $id;
        }
        return $this->channels($id);
    }

    /**
     * @param string|array $channels
     * @param int $id
     * @return array
     */
    public function unsubscribe(string|array $channels, int $id): array
    {
        foreach ((array)$channels as $name) {
            $this->checkExpired($name);
            if (isset($this->channels[$name][$id])) {
                unset($this->channels[$name][$id]);
            }
            if (isset($this->channels[$name]) && empty($this->channels[$name])) {
                unset($this->channels[$name], $this->expire[$name]);
            }
        }

        return $this->channels($id);
    }

    /**
     * @param string|array $channels
     * @return array
     */
    public function publish(string|array $channels): array
    {
        $result = [];
        foreach ((array)$channels as $name) {
            $this->checkExpired($name);
            if (!isset($this->channels[$name])) {
                continue;
            }
            $result[] = ['id' => $this->channels[$name], 'channel' => $name];
        }
        return $result;
    }

    /**
     * @param int $id
     * @return array
     */
    public function channels(int $id): array
    {
        $this->purgeExpired();
        return array_keys(array_filter($this->channels, fn($item) => isset($item[$id])));
    }

    /**
     * @param int $id
     * @return bool
     */
    public function unsubscribeAll(int $id): bool
    {
        $this->purgeExpired();
        $this->unsubscribe(array_keys($this->channels), $id);
        return true;
    }

    /**
     * @param string $channel
     * @param int $ttl
     * @return bool
     */
    public function expire(string $channel, int $ttl): bool
    {
        $this->checkExpired($channel);
        if (!isset($this->channels[$channel])) {
            return false;
        }

        if ($ttl <= 0) {
            unset($this->channels[$channel], $this->expire[$channel]);
            return true;
        }

        $this->expire[$channel] = time() + $ttl;
        return true;
    }

    /**
     * @param string $channel
     * @return int
     */
    public function ttl(string $channel): int
    {
        $this->checkExpired($channel);
        if (!isset($this->channels[$channel])) {
            return -2;
        }
        if (!isset($this->expire[$channel])) {
            return -1;
        }

        return max(0, $this->expire[$channel] - time());
    }

    /**
     * @return void
     */
    public function purgeExpired(): void
    {
        foreach (array_keys($this->expire) as $channel) {
            $this->checkExpired($channel);
        }
    }

    /**
     * @param string $channel
     * @return void
     */
    protected function checkExpired(string $channel): void
    {
        if (isset($this->expire[$channel]) && $this->expire[$channel] <= time()) {
            unset($this->channels[$channel], $this->expire[$channel]);
        }
    }
}
