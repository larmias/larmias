<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole\WebSocket;

use Larmias\Engine\Constants\Event;
use Larmias\Engine\Swoole\Concerns\HasHttpServer;
use Larmias\Engine\Swoole\Concerns\HasIdGenerator;
use Larmias\Engine\Swoole\Server as BaseServer;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Swoole\WebSocket\CloseFrame;
use Swoole\WebSocket\Frame as SwooleFrame;
use Throwable;

class Server extends BaseServer
{
    use HasHttpServer;
    use HasIdGenerator;

    public function process(): void
    {
        $this->initServer();
        $this->initHttpServer();

        $this->httpServer->handle('/', function (SwooleRequest $req, SwooleResponse $resp): void {
            if (! $resp->upgrade()) {
                return;
            }

            $connection = null;
            try {
                [$request, $response] = $this->makeRequestAndResponse($req, $resp);

                $connection = new Connection($this->generateId(), $request, $response);
                $this->join($connection);
                $this->trackIdleConnection($connection);
                $this->runLifecycle(function () use ($connection): void {
                    $this->trigger(Event::ON_OPEN, [$connection]);
                });

                while ($this->running) {
                    $data = $connection->recv();
                    if ($data === '' || $data === false || $data instanceof CloseFrame) {
                        break;
                    }
                    if (! $data instanceof SwooleFrame) {
                        continue;
                    }

                    $this->runLifecycle(function () use ($connection, $data): void {
                        $frame = Frame::from($data);
                        $this->connHeartbeatCheck($connection);
                        try {
                            $this->trigger(Event::ON_MESSAGE, [$connection, $frame]);
                        } finally {
                            $this->markConnectionProcessed($connection);
                        }
                    });
                }
            } catch (Throwable $e) {
                $this->printException($e);
            } finally {
                if ($connection !== null) {
                    try {
                        $this->closeConnection($connection);
                    } catch (Throwable $e) {
                        $this->printException($e);
                    }
                    try {
                        $this->runLifecycle(function () use ($connection): void {
                            $this->trigger(Event::ON_CLOSE, [$connection]);
                        });
                    } catch (Throwable $e) {
                        $this->printException($e);
                    }
                }
            }
        });

        $this->waiter->add(fn () => $this->start());

        $this->wait(fn () => $this->shutdown());
    }

    public function onServerStart(): void
    {
        $this->httpServer->start();
    }

    public function onServerShutdown(): void
    {
        $this->httpServer->shutdown();
    }

    /**
     * 在所属连接的协程内串行执行生命周期回调，并纳入关闭等待.
     * @throws Throwable
     */
    protected function runLifecycle(callable $callback): void
    {
        $error = null;
        $this->waiter->track(function () use ($callback, &$error): void {
            try {
                $callback();
            } catch (Throwable $e) {
                $error = $e;
            }
        });
        if ($error !== null) {
            throw $error;
        }
    }
}
