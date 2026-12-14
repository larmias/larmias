<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole\WebSocket;

use Larmias\Engine\Swoole\Concerns\HasHttpServer;
use Larmias\Engine\Swoole\Concerns\HasIdGenerator;
use Larmias\Engine\Swoole\Server as BaseServer;
use Larmias\Engine\Constants\Event;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Swoole\WebSocket\CloseFrame;
use Swoole\WebSocket\Frame as SwooleFrame;
use Throwable;

class Server extends BaseServer
{
    use HasHttpServer, HasIdGenerator;

    /**
     * @return void
     */
    public function process(): void
    {
        $this->initServer();
        $this->initHttpServer();

        $this->httpServer->handle('/', function (SwooleRequest $req, SwooleResponse $resp) {
            try {
                $resp->upgrade();

                [$request, $response] = $this->makeRequestAndResponse($req, $resp);

                $connection = new Connection($this->generateId(), $request, $response);
                $this->join($connection);
                $this->trackIdleConnection($connection);
                $this->waiter->add(function () use ($connection) {
                    $this->trigger(Event::ON_OPEN, [$connection]);
                });

                while ($this->running) {
                    $data = $connection->recv();
                    if ($data === '' || $data === false || $data instanceof CloseFrame) {
                        break;
                    }
                    if (!$data instanceof SwooleFrame) {
                        continue;
                    }

                    $this->waiter->add(function () use ($connection, $data) {
                        $frame = Frame::from($data);
                        $this->connHeartbeatCheck($connection);
                        try {
                            $this->trigger(Event::ON_MESSAGE, [$connection, $frame]);
                        } finally {
                            $this->markConnectionProcessed($connection);
                        }
                    });
                }

                $connection->close();
                $this->waiter->add(function () use ($connection) {
                    $this->trigger(Event::ON_CLOSE, [$connection]);
                });
            } catch (Throwable $e) {
                $this->printException($e);
            }
        });

        $this->waiter->add(fn() => $this->start());

        $this->wait(fn() => $this->shutdown());
    }

    /**
     * @return void
     */
    public function onServerStart(): void
    {
        $this->httpServer->start();
    }

    /**
     * @return void
     */
    public function onServerShutdown(): void
    {
        $this->httpServer->shutdown();
    }
}