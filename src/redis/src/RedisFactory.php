<?php

declare(strict_types=1);

namespace Larmias\Redis;

use InvalidArgumentException;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Redis\ConnectionInterface;
use Larmias\Contracts\Redis\RedisFactoryInterface;
use Throwable;

use function is_array;
use function sprintf;

class RedisFactory implements RedisFactoryInterface
{
    /**
     * @var ConnectionInterface[]
     */
    protected array $proxies = [];

    public function __construct(protected ContainerInterface $container, protected ConfigInterface $config)
    {
    }

    /**
     * @throws Throwable
     */
    public function get(?string $name = null): ConnectionInterface
    {
        $name ??= (string) $this->config->get('redis.default', 'default');

        if (! isset($this->proxies[$name])) {
            $config = $this->config->get('redis.connections.' . $name);
            if (! is_array($config)) {
                // 连接名写错时直接报错，避免静默连到默认实例、把数据写进错误的 Redis
                throw new InvalidArgumentException(sprintf('Redis connection [%s] is not configured.', $name));
            }
            $config['name'] = $name;
            $this->proxies[$name] = new RedisProxy($this->container, $config);
        }
        return $this->proxies[$name];
    }
}
