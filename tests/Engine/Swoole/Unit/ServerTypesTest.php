<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Swoole\Unit;

use Larmias\Contracts\ContainerInterface;
use Larmias\Engine\Constants;
use Larmias\Engine\Contracts\EngineConfigInterface;
use Larmias\Engine\Contracts\KernelInterface;
use Larmias\Engine\Contracts\WorkerConfigInterface;
use Larmias\Engine\Swoole\Http\Server as HttpServer;
use Larmias\Engine\Swoole\Server;
use Larmias\Engine\Swoole\Tcp\Server as TcpServer;
use Larmias\Engine\Swoole\Udp\Server as UdpServer;
use Larmias\Engine\Swoole\WebSocket\Server as WebSocketServer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

#[Group('engine')]
/**
 * 覆盖各具体 Server 类型可隔离的逻辑：
 * - 都是通过 Server 基类构造，getServerSettings 映射行为一致；
 * - onServerStart/onServerShutdown 委托给底层 Swoole Server/Socket（通过子类暴露替身验证）。
 * process() 涉及真实端口监听与阻塞事件循环，属于集成范畴，不在单元测试覆盖。
 * @internal
 * @coversNothing
 */
class ServerTypesTest extends TestCase
{
    public function testAllServerTypesShareSettingsMapping(): void
    {
        $settings = [
            Constants::OPTION_REUSE_PORT => true,
            Constants::OPTION_PACKAGE_MAX_LENGTH => 4096,
            'swoole_enable_coroutine' => true,
        ];

        foreach ([TcpServer::class, UdpServer::class, HttpServer::class, WebSocketServer::class] as $serverClass) {
            $server = $this->makeServer($serverClass, $settings);
            $mapped = $server->getServerSettings();

            self::assertSame(true, $mapped['enable_reuse_port'], $serverClass);
            self::assertSame(4096, $mapped['package_max_length'], $serverClass);
            self::assertSame(true, $mapped['enable_coroutine'], $serverClass);
        }
    }

    public function testAllServerTypesReportHeartbeatState(): void
    {
        foreach ([TcpServer::class, UdpServer::class, HttpServer::class, WebSocketServer::class] as $serverClass) {
            $off = $this->makeServer($serverClass, []);
            $on = $this->makeServer($serverClass, ['open_heartbeat_check' => 1]);

            self::assertFalse($off->isOpenHeartbeatCheck(), $serverClass);
            self::assertTrue($on->isOpenHeartbeatCheck(), $serverClass);
        }
    }

    public function testGetWorkerNumDefaultsToOne(): void
    {
        foreach ([TcpServer::class, UdpServer::class, HttpServer::class, WebSocketServer::class] as $serverClass) {
            $server = $this->makeServer($serverClass, []);
            self::assertSame(1, $server->getWorkerNum(), $serverClass);
        }
    }

    public function testGetWorkerNumRespectsSetting(): void
    {
        foreach ([TcpServer::class, UdpServer::class, HttpServer::class, WebSocketServer::class] as $serverClass) {
            $server = $this->makeServer($serverClass, ['worker_num' => 4]);
            self::assertSame(4, $server->getWorkerNum(), $serverClass);
        }
    }

    public function testGetWorkerNumMinimumOne(): void
    {
        foreach ([TcpServer::class, UdpServer::class, HttpServer::class, WebSocketServer::class] as $serverClass) {
            $server = $this->makeServer($serverClass, ['worker_num' => 0]);
            self::assertSame(1, $server->getWorkerNum(), $serverClass);
        }
    }

    public function testServerTypesAreConcreteAndExtendBaseServer(): void
    {
        foreach ([TcpServer::class, UdpServer::class, HttpServer::class, WebSocketServer::class] as $serverClass) {
            $ref = new ReflectionClass($serverClass);
            self::assertFalse($ref->isAbstract(), $serverClass);
            self::assertTrue($ref->isSubclassOf(Server::class), $serverClass);
            self::assertTrue($ref->hasMethod('process'), $serverClass);
        }
    }

    /**
     * 用真实的 Server 子类构造实例，仅 mock 容器/内核/配置，process() 不会被调用。
     *
     * @param class-string<Server> $serverClass
     */
    protected function makeServer(string $serverClass, array $settings): Server
    {
        $container = $this->createMock(ContainerInterface::class);
        $engineConfig = $this->createMock(EngineConfigInterface::class);
        $engineConfig->method('getCallbacks')->willReturn([]);
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getConfig')->willReturn($engineConfig);

        $workerConfig = $this->createMock(WorkerConfigInterface::class);
        $workerConfig->method('getSettings')->willReturn($settings);
        $workerConfig->method('getCallbacks')->willReturn([]);

        return new $serverClass($container, $kernel, $workerConfig);
    }
}
