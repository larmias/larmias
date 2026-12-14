<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole\Udp;

use Larmias\Engine\Constants;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Swoole\Server as BaseServer;
use Swoole\Coroutine\Socket;
use RuntimeException;
use Throwable;
use function defined;
use const AF_INET;
use const SOCK_DGRAM;

class Server extends BaseServer
{
    protected Socket $socket;

    /**
     * @return void
     */
    public function process(): void
    {
        $this->initServer();
        $this->start();
        $this->wait(fn() => $this->shutdown());
    }

    /**
     * @return void
     */
    public function onServerStart(): void
    {
        $this->socket = new Socket(AF_INET, SOCK_DGRAM, 0);
        $reusePort = (bool) $this->getSettings(Constants::OPTION_REUSE_PORT, $this->getWorkerNum() > 1);
        if ($reusePort && defined('SOL_SOCKET') && defined('SO_REUSEPORT')) {
            $this->socket->setOption(SOL_SOCKET, SO_REUSEPORT, 1);
        }

        [$host, $port] = [$this->getWorkerConfig()->getHost(), $this->getWorkerConfig()->getPort()];
        if (!$this->socket->bind($host, $port)) {
            throw new RuntimeException("bind({$host}:{$port}) failed", $this->socket->errCode);
        }

        $this->waiter->add(function () {
            while ($this->running) {
                $peer = null;
                $data = $this->socket->recvfrom($peer);
                if ($data === false) {
                    if (!$this->isRunning()) {
                        break;
                    }
                    continue;
                }

                $connection = new Connection($this->socket, $peer);
                $this->waiter->add(function () use ($connection, $data) {
                    try {
                        $this->trigger(Event::ON_PACKET, [$connection, $data]);
                    } catch (Throwable $e) {
                        $this->printException($e);
                    }
                });
            }
        });
    }

    /**
     * @return void
     */
    public function onServerShutdown(): void
    {
        $this->running = false;
        $this->socket->cancel();
        $this->socket->close();
    }
}
