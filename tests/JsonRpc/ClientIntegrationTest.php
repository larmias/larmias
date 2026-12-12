<?php

declare(strict_types=1);

namespace LarmiasTest\JsonRpc;

use Larmias\Config\Config;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Di\Container;
use Larmias\Engine\Coroutine\ChannelFactory;
use Larmias\Engine\Swoole;
use Larmias\JsonRpc\Client;
use Larmias\JsonRpc\Providers\JsonRpcServiceProvider;
use Larmias\Testing\Traits\StartsLocalServer;
use LarmiasTest\JsonRpc\Service\UserService;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class ClientIntegrationTest extends TestCase
{
    use StartsLocalServer;

    public function testClientCall(): void
    {
        $this->requireExtension('swoole');
        static::disableTestServersInEngine();
        $this->skipIfTestServersDisabled();
        $port = static::startTestServer(__DIR__ . '/loopback_server.php');
        try {
            $container = new Container();
            $container->bind([
                ConfigInterface::class => new Config(['jsonRpc' => ['host' => '127.0.0.1', 'port' => $port, 'recv_timeout' => 2]]),
                ContextInterface::class => Swoole\Context::class,
                CoroutineInterface::class => Swoole\Coroutine::class,
                ChannelFactoryInterface::class => ChannelFactory::class,
                TimerInterface::class => Swoole\Timer::class,
            ]);
            (new JsonRpcServiceProvider($container))->register();
            $result = (new Client($container))->call(UserService::class . '@getUserInfo', 1);
            self::assertSame(1, $result['id']);
        } finally {
            static::stopAllTestServers();
        }
    }
}
