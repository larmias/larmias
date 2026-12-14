<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole\Tcp;

use Larmias\Engine\Constants;
use Larmias\Engine\Swoole\Concerns\HasIdGenerator;
use Larmias\Engine\Swoole\Server as BaseServer;
use Swoole\Coroutine\Server as TcpServer;
use Swoole\Coroutine\Server\Connection as TcpConnection;
use Swoole\Exception as SwooleException;
use Larmias\Engine\Constants\Event;
use Throwable;

class Server extends BaseServer
{
    use HasIdGenerator;

    /**
     * @var TcpServer
     */
    protected TcpServer $server;

    /**
     * @return void
     * @throws SwooleException
     */
    public function process(): void
    {
        $this->initServer();

        $reusePort = (bool) $this->getSettings(Constants::OPTION_REUSE_PORT, $this->getWorkerNum() > 1);
        $this->server = new TcpServer($this->getWorkerConfig()->getHost(), $this->getWorkerConfig()->getPort(),
            (bool)$this->getSettings(Constants::OPTION_SSL, false),
            $reusePort
        );

        $this->server->set($this->getServerSettings());

        $protocol = $this->getSettings('protocol');
        $maxPackageSize = (int)$this->getSettings('max_package_size',
            (int)$this->getSettings(Constants::OPTION_PACKAGE_MAX_LENGTH, 0));

        $this->server->handle(function (TcpConnection $tcpConnection) use ($protocol, $maxPackageSize) {
            try {
                $connection = new Connection($this->generateId(), $tcpConnection);
                $connection->onError = function (Throwable $e): void {
                    $this->printException($e);
                };

                $connection->setOptions([
                    'protocol' => $protocol,
                    'max_package_size' => $maxPackageSize,
                ]);

                $connection->startCoRecv();
                $this->join($connection);
                $this->trackIdleConnection($connection);

                $this->waiter->add(fn() => $this->trigger(Event::ON_CONNECT, [$connection]));

                while ($this->running) {
                    $data = $connection->recv();
                    if ($data === '' || $data === false) {
                        break;
                    }
                    $this->waiter->add(function () use ($connection, $data) {
                        $this->connHeartbeatCheck($connection);
                        try {
                            $this->trigger(Event::ON_RECEIVE, [$connection, $data]);
                        } finally {
                            $this->markConnectionProcessed($connection);
                        }
                    });
                }
                $connection->close();
                $this->waiter->add(fn() => $this->trigger(Event::ON_CLOSE, [$connection]));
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
        $this->server->start();
    }

    /**
     * @return void
     */
    public function onServerShutdown(): void
    {
        $this->server->shutdown();
    }
}