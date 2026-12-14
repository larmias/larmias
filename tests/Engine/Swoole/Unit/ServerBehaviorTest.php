<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Swoole\Unit;

use Closure;
use Larmias\Engine\Contracts\WorkerConfigInterface;
use Larmias\Engine\Swoole\Concerns\HasHttpServer;
use Larmias\Engine\Swoole\Concerns\HasIdGenerator;
use Larmias\Engine\Swoole\Http\Request;
use Larmias\Engine\Swoole\Http\Response;
use Larmias\Engine\Swoole\Server;
use Larmias\Engine\Swoole\Tcp\Connection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Swoole\Coroutine\Server\Connection as SwooleTcpConnection;
use WeakMap;

/**
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class ServerBehaviorTest extends TestCase
{
    public function testHasIdGeneratorGeneratesIncreasingIds(): void
    {
        $user = new class {
            use HasIdGenerator;

            public function init(): void
            {
                $this->initIdGenerator();
            }
        };
        $user->init();

        $id1 = $user->generateId();
        $id2 = $user->generateId();
        self::assertIsInt($id1);
        self::assertGreaterThan($id1, $id2);
    }

    public function testGenerateIdFallsBackToStaticSequence(): void
    {
        // 模拟没有 Swoole\Atomic 的环境：仍然要能稳定自增
        $user = new class {
            use HasIdGenerator;

            public function init(): void
            {
                $this->initIdGenerator();
                $this->idGenerator = null;
            }
        };
        $user->init();

        $id1 = $user->generateId();
        $id2 = $user->generateId();
        self::assertSame(1, $id1);
        self::assertSame(2, $id2);
    }

    public function testMakeRequestAndResponseWrapsSwooleObjects(): void
    {
        if (! class_exists(\Swoole\Http\Request::class)) {
            require_once dirname(__DIR__, 3) . '/vendor/swoole/ide-helper/src/swoole/Swoole/Http/Request.php';
        }
        if (! class_exists(\Swoole\Http\Response::class)) {
            require_once dirname(__DIR__, 3) . '/vendor/swoole/ide-helper/src/swoole/Swoole/Http/Response.php';
        }

        $server = $this->makeServer([]);
        $swooleRequest = new \Swoole\Http\Request();
        $swooleResponse = new \Swoole\Http\Response();

        [$request, $response] = $server->makeRequestAndResponse($swooleRequest, $swooleResponse);
        self::assertInstanceOf(Request::class, $request);
        self::assertInstanceOf(Response::class, $response);
        self::assertSame($swooleResponse, $response->getSwooleResponse());
    }

    public function testJoinTracksConnection(): void
    {
        $result = [];
        \Swoole\Coroutine\run(function () use (&$result) {
            $server = $this->makeServerWithMap();
            $raw = $this->createMock(SwooleTcpConnection::class);
            $connection = new Connection(42, $raw);

            $result['before'] = $server->isJoined($connection);
            $server->join($connection);
            $result['after'] = $server->isJoined($connection);
            $server->join($connection);
            $result['afterTwice'] = $server->isJoined($connection);
        });

        self::assertFalse($result['before']);
        self::assertTrue($result['after']);
        self::assertTrue($result['afterTwice']);
    }

    public function testCloseConnectionRemovesFromMap(): void
    {
        $result = [];
        \Swoole\Coroutine\run(function () use (&$result) {
            $server = $this->makeServerWithMap();
            $raw = $this->createMock(SwooleTcpConnection::class);
            $raw->method('close')->willReturn(true);
            $connection = new Connection(42, $raw);

            $server->join($connection);
            $result['joined'] = $server->isJoined($connection);
            $server->closeConnection($connection);
            $result['afterClose'] = $server->isJoined($connection);
        });

        self::assertTrue($result['joined']);
        self::assertFalse($result['afterClose']);
    }

    public function testConnHeartbeatCheckMarksProcessingAndJoins(): void
    {
        $result = [];
        \Swoole\Coroutine\run(function () use (&$result) {
            // 开启心跳检查
            $server = $this->makeServerWithMap(['open_heartbeat_check' => true]);
            $raw = $this->createMock(SwooleTcpConnection::class);
            $connection = new Connection(42, $raw);

            $result['before'] = $server->heartbeatOf($connection);
            $server->connHeartbeatCheck($connection);
            $result['after'] = $server->heartbeatOf($connection);
            $result['joined'] = $server->isJoined($connection);
        });

        self::assertNull($result['before']);
        self::assertIsArray($result['after']);
        self::assertTrue($result['after']['processing']);
        self::assertGreaterThan(0, $result['after']['last']);
        self::assertTrue($result['joined']);
    }

    public function testConnHeartbeatCheckSkipsWhenDisabled(): void
    {
        $result = [];
        \Swoole\Coroutine\run(function () use (&$result) {
            $server = $this->makeServerWithMap([]);
            $raw = $this->createMock(SwooleTcpConnection::class);
            $connection = new Connection(42, $raw);

            $server->connHeartbeatCheck($connection);
            $result['meta'] = $server->heartbeatOf($connection);
            $result['joined'] = $server->isJoined($connection);
        });

        self::assertNull($result['meta']);
        self::assertFalse($result['joined']);
    }

    public function testTrackIdleAndMarkProcessed(): void
    {
        $result = [];
        \Swoole\Coroutine\run(function () use (&$result) {
            $server = $this->makeServerWithMap(['open_heartbeat_check' => true]);
            $connection = new Connection(7, $this->createMock(SwooleTcpConnection::class));

            $server->trackIdleConnection($connection);
            $result['idle'] = $server->heartbeatOf($connection);

            $server->connHeartbeatCheck($connection);
            $result['processing'] = $server->heartbeatOf($connection);

            $server->markConnectionProcessed($connection);
            $result['processed'] = $server->heartbeatOf($connection);
        });

        self::assertIsArray($result['idle']);
        self::assertFalse($result['idle']['processing']);
        self::assertTrue($result['processing']['processing']);
        self::assertFalse($result['processed']['processing']);
    }

    public function testStartAndShutdownCallbacks(): void
    {
        $server = $this->makeServerWithMap();
        $started = false;
        $shutdown = false;
        $server->onStartCallback = function () use (&$started) {
            $started = true;
        };
        $server->onShutdownCallback = function () use (&$shutdown) {
            $shutdown = true;
        };

        $server->start();
        self::assertTrue($started);

        $server->shutdown();
        self::assertTrue($shutdown);
    }

    public function testInitServerRequiresCoroutineContext(): void
    {
        $server = $this->makeServer([]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('enable_coroutine');
        $server->initServer();
    }

    public function testInitServerSetsWaiterErrorHandler(): void
    {
        $server = $this->makeServer([]);

        \Swoole\Coroutine\run(function () use ($server) {
            $server->initServer();
            $ref = new \ReflectionProperty($server, 'waiter');
            $waiter = $ref->getValue($server);
            self::assertInstanceOf(\Larmias\Engine\Swoole\Coroutine\Waiter::class, $waiter);
            $waiter->done();
        });
    }

    /**
     * 构造一个使用 HasHttpServer trait 的 Server 子类，便于验证包装逻辑.
     */
    protected function makeServer(array $settings): Server
    {
        $workerConfig = $this->createMock(WorkerConfigInterface::class);
        $workerConfig->method('getSettings')->willReturn($settings);

        return new class($workerConfig) extends Server {
            use HasHttpServer;

            public function __construct(private WorkerConfigInterface $config)
            {
            }

            public function getSettings(?string $name = null, mixed $default = null): mixed
            {
                $settings = $this->config->getSettings();
                return $name === null ? $settings : ($settings[$name] ?? $default);
            }

            public function getWorkerConfig(): WorkerConfigInterface
            {
                return $this->config;
            }

            public function process(): void
            {
            }
        };
    }

    /**
     * 构造暴露 connectionMap 操作的 Server 测试替身.
     */
    protected function makeServerWithMap(array $settings = []): Server
    {
        $workerConfig = $this->createMock(WorkerConfigInterface::class);
        $workerConfig->method('getSettings')->willReturn($settings);

        return new class($workerConfig) extends Server {
            public ?WeakMap $exposedMap = null;

            public ?Closure $onStartCallback = null;

            public ?Closure $onShutdownCallback = null;

            public function __construct(private WorkerConfigInterface $config)
            {
                $this->connectionMap = new WeakMap();
                $this->heartbeatMap = new WeakMap();
                $this->exposedMap = $this->connectionMap;
            }

            public function getSettings(?string $name = null, mixed $default = null): mixed
            {
                $settings = $this->config->getSettings();
                return $name === null ? $settings : ($settings[$name] ?? $default);
            }

            public function process(): void
            {
            }

            public function isJoined($connection): bool
            {
                return isset($this->connectionMap[$connection]);
            }

            public function heartbeatOf($connection): ?array
            {
                return $this->heartbeatMap[$connection] ?? null;
            }

            public function onServerStart(): void
            {
                if ($this->onStartCallback) {
                    ($this->onStartCallback)();
                }
            }

            public function onServerShutdown(): void
            {
                if ($this->onShutdownCallback) {
                    ($this->onShutdownCallback)();
                }
            }
        };
    }
}
