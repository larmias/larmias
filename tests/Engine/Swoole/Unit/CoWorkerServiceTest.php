<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Swoole\Unit;

use Closure;
use Larmias\Engine\Swoole\Contracts\WorkerInterface;
use Larmias\Engine\Swoole\ProcessManager;
use Larmias\Engine\Swoole\Scheduler\CoWorkerScheduler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine\Client as CoClient;
use Swoole\Coroutine\Http\Client as CoHttpClient;
use Swoole\Coroutine\Http\Server as CoHttpServer;
use Swoole\Coroutine\Server as CoServer;
use Swoole\Coroutine\Server\Connection as CoConnection;
use Swoole\Coroutine\Socket;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Swoole\Timer;
use Throwable;

#[Group('engine')]
/**
 * 验证 CoWorkerScheduler 协程调度模式下，承载网络服务的 Worker 能正常启动并处理请求。
 * 每个用例使用独立端口，不依赖多进程（Swoole\Process / fork）。
 * @internal
 * @coversNothing
 */
class CoWorkerServiceTest extends TestCase
{
    /** @var array<int> 已用端口，避免冲突 */
    private static array $usedPorts = [];

    protected function setUp(): void
    {
        if (! class_exists(CoServer::class)) {
            self::markTestSkipped('Swoole Coroutine Server 不可用。');
        }
        ProcessManager::setRunning(true);
    }

    public function testTcpServiceHandlesRequestUnderCoWorkerScheduler(): void
    {
        $port = $this->pickPort();
        $result = ['serverReceived' => null, 'clientGot' => null, 'lifecycle' => []];

        $worker = new ServiceWorker(function () use ($port, &$result) {
            $server = new CoServer('127.0.0.1', $port, false);
            $server->handle(function (CoConnection $conn) use (&$result, $server) {
                $data = $conn->recv();
                $result['serverReceived'] = $data;
                $conn->send('echo:' . $data);
                $conn->close();
                $server->shutdown();
            });
            $server->start();
        }, $result['lifecycle']);

        $scheduler = new CoWorkerScheduler([$worker]);

        // scheduler.start() 会阻塞直到协程结束；客户端验证放入另一个协程，
        // 通过 Timer 延迟启动，等服务端协程就绪。
        Timer::after(80, function () use ($port, &$result) {
            go(function () use ($port, &$result) {
                $client = new CoClient(SWOOLE_SOCK_TCP);
                if ($client->connect('127.0.0.1', $port, 0.5)) {
                    $client->send('hello');
                    $result['clientGot'] = $client->recv();
                    $client->close();
                }
            });
        });

        $scheduler->start();

        self::assertSame('hello', $result['serverReceived']);
        self::assertSame('echo:hello', $result['clientGot']);
        self::assertSame(['start:0', 'process', 'stop'], $result['lifecycle']);
    }

    public function testUdpServiceHandlesPacketUnderCoWorkerScheduler(): void
    {
        if (! class_exists(Socket::class)) {
            self::markTestSkipped('Swoole Coroutine Socket 不可用。');
        }
        $port = $this->pickPort();
        $result = ['serverReceived' => null, 'clientGot' => null, 'lifecycle' => []];

        $worker = new ServiceWorker(function () use ($port, &$result) {
            $socket = new Socket(AF_INET, SOCK_DGRAM, 0);
            $socket->bind('127.0.0.1', $port);
            $peer = null;
            $data = $socket->recvfrom($peer);
            $result['serverReceived'] = $data;
            $socket->sendto($peer['address'], $peer['port'], 'pong:' . $data);
            $socket->close();
        }, $result['lifecycle']);

        $scheduler = new CoWorkerScheduler([$worker]);

        Timer::after(80, function () use ($port, &$result) {
            go(function () use ($port, &$result) {
                $client = new Socket(AF_INET, SOCK_DGRAM, 0);
                $client->sendto('127.0.0.1', $port, 'ping');
                $peer = null;
                $result['clientGot'] = $client->recvfrom($peer);
                $client->close();
            });
        });

        $scheduler->start();

        self::assertSame('ping', $result['serverReceived']);
        self::assertSame('pong:ping', $result['clientGot']);
        self::assertSame(['start:0', 'process', 'stop'], $result['lifecycle']);
    }

    public function testHttpServiceHandlesRequestUnderCoWorkerScheduler(): void
    {
        if (! class_exists(CoHttpServer::class)) {
            self::markTestSkipped('Swoole Coroutine Http Server 不可用。');
        }
        $port = $this->pickPort();
        $result = ['serverPath' => null, 'clientBody' => null, 'clientStatus' => null, 'lifecycle' => []];

        $worker = new ServiceWorker(function () use ($port, &$result) {
            $server = new CoHttpServer('127.0.0.1', $port, false);
            $server->handle('/', function (SwooleRequest $req, SwooleResponse $resp) use (&$result, $server) {
                $result['serverPath'] = $req->server['request_uri'] ?? '';
                $resp->end('hello-http');
                $server->shutdown();
            });
            $server->start();
        }, $result['lifecycle']);

        $scheduler = new CoWorkerScheduler([$worker]);

        Timer::after(80, function () use ($port, &$result) {
            go(function () use ($port, &$result) {
                $client = new CoHttpClient('127.0.0.1', $port);
                $client->get('/');
                $result['clientBody'] = $client->body;
                $result['clientStatus'] = $client->statusCode;
                $client->close();
            });
        });

        $scheduler->start();

        self::assertSame('/', $result['serverPath']);
        self::assertSame('hello-http', $result['clientBody']);
        self::assertSame(200, $result['clientStatus']);
        self::assertSame(['start:0', 'process', 'stop'], $result['lifecycle']);
    }

    /**
     * 选取一个未使用的本地端口（20000-30000 范围随机）.
     */
    private function pickPort(): int
    {
        do {
            $port = random_int(20000, 30000);
        } while (in_array($port, self::$usedPorts, true));
        self::$usedPorts[] = $port;
        return $port;
    }
}

/**
 * 承载网络服务的测试 Worker：process() 中执行真实的 Swoole 服务逻辑。
 */
class ServiceWorker implements WorkerInterface
{
    public int $workerNum = 1;

    /** @param array<int, string> $lifecycle */
    public function __construct(private Closure $service, public array &$lifecycle)
    {
    }

    public function workerStart(int $workerId): void
    {
        $this->lifecycle[] = 'start:' . $workerId;
    }

    public function process(): void
    {
        $this->lifecycle[] = 'process';
        ($this->service)();
    }

    public function workerStop(): void
    {
        $this->lifecycle[] = 'stop';
    }

    public function getWorkerNum(): int
    {
        return $this->workerNum;
    }

    public function printException(Throwable $e): void
    {
        $this->lifecycle[] = 'exception:' . $e->getMessage();
    }
}
