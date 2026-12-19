<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot;

use Larmias\Ai\Bot\Contracts\BotClientInterface;
use Larmias\Ai\Bot\Contracts\BotManagerInterface;
use Larmias\Ai\Bot\Contracts\TransportFactoryInterface;
use Larmias\Ai\Bot\Exceptions\BotException;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\TimerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use function array_merge;
use function class_exists;
use function get_debug_type;
use function is_a;
use function is_array;
use function is_string;
use function sprintf;

/**
 * 按配置装配智能机器人客户端。
 *
 * 配置位于 ai.bot，一个机器人对应一条长连接；
 * 同一机器人只能保持一条有效连接，多副本部署请使用主备切换。
 */
class BotManager implements BotManagerInterface
{
    /** @var array<string, BotClientInterface> */
    private array $clients = [];

    public function __construct(
        private readonly ConfigInterface $config,
        private readonly TransportFactoryInterface $factory,
        private readonly ?ContainerInterface $container = null,
    ) {
    }

    public function client(?string $name = null): BotClientInterface
    {
        $name ??= (string) $this->getConfig('default', '');

        if ($name === '') {
            throw new BotException('未配置默认机器人 ai.bot.default。');
        }

        return $this->make($name);
    }

    public function make(string $name, array $options = []): BotClientInterface
    {
        if ($options === [] && isset($this->clients[$name])) {
            return $this->clients[$name];
        }

        // 同一个机器人只能有一条有效连接，临时覆盖配置会与已缓存的连接互相踢下线
        if ($options !== [] && isset($this->clients[$name])) {
            throw new BotException(sprintf(
                '机器人 [%s] 已存在连接实例，不能再按临时配置创建（同一机器人只能保持一条有效连接）。',
                $name
            ));
        }

        $config = $this->getConfig('bots.' . $name);

        if (! is_array($config) || $config === []) {
            throw new BotException(sprintf('机器人 [%s] 未配置。', $name));
        }

        $config = array_merge($config, $options);
        $config['download'] = array_merge(
            (array) $this->getConfig('download', []),
            is_array($config['download'] ?? null) ? $config['download'] : []
        );
        $driver = (string) ($config['driver'] ?? 'wecom');

        if ($driver !== 'wecom') {
            throw new BotException(sprintf('暂不支持的机器人驱动 [%s]。', $driver));
        }

        $class = $config['client'] ?? BotClient::class;

        if (! is_string($class) || ! class_exists($class) || ! is_a($class, BotClient::class, true)) {
            throw new BotException(sprintf(
                '机器人客户端类 [%s] 不合法，必须继承 %s。',
                is_string($class) ? $class : get_debug_type($class),
                BotClient::class
            ));
        }

        $client = new $class(
            $config,
            $this->factory->make($config),
            $this->service(LoggerInterface::class),
            $this->service(CoroutineInterface::class),
            $this->service(TimerInterface::class),
        );

        if ($options === []) {
            $this->clients[$name] = $client;
        }

        return $client;
    }

    public function getConfig(?string $key = null, mixed $default = null): mixed
    {
        return $this->config->get($key === null ? 'ai.bot' : 'ai.bot.' . $key, $default);
    }

    /**
     * 从容器取可选依赖，未注册时返回 null。
     *
     * @template T of object
     * @param class-string<T> $id
     * @return null|T
     */
    protected function service(string $id): ?object
    {
        if ($this->container === null || (! $this->container->has($id) && ! $this->container->exists($id))) {
            return null;
        }

        try {
            return $this->container->get($id);
        } catch (Throwable) {
            return null;
        }
    }
}
