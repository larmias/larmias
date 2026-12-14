<?php

declare(strict_types=1);

namespace Larmias\Engine\WorkerMan\Tcp;

use Larmias\Engine\Constants;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\WorkerMan\Server as BaseServer;
use Workerman\Connection\TcpConnection;
use Throwable;

class Server extends BaseServer
{
    /**
     * @var string
     */
    protected string $protocol = 'tcp';

    /**
     * @param TcpConnection $tcpConnection
     * @return void
     */
    public function onConnect(TcpConnection $tcpConnection): void
    {
        try {
            $this->applyConnectionOptions($tcpConnection);
            $connection = new Connection($tcpConnection);
            $this->trigger(Event::ON_CONNECT, [$connection]);
        } catch (Throwable $e) {
            $this->logException($e);
            $tcpConnection->close();
        } finally {
            $this->clearContext();
        }
    }

    /**
     * @param TcpConnection $tcpConnection
     * @param mixed $data
     * @return void
     */
    public function onMessage(TcpConnection $tcpConnection, mixed $data): void
    {
        try {
            $this->applyConnectionOptions($tcpConnection);
            $connection = new Connection($tcpConnection);
            $this->trigger(Event::ON_RECEIVE, [$connection, $data]);
        } catch (Throwable $e) {
            $this->logException($e);
        } finally {
            $this->clearContext();
        }
    }

    /**
     * @param TcpConnection $tcpConnection
     * @return void
     */
    public function onClose(TcpConnection $tcpConnection): void
    {
        try {
            $connection = new Connection($tcpConnection);
            $this->trigger(Event::ON_CLOSE, [$connection]);
        } catch (Throwable $e) {
            $this->logException($e);
        } finally {
            $this->clearContext();
        }
    }

    /**
     * @param TcpConnection $tcpConnection
     * @return void
     */
    protected function applyConnectionOptions(TcpConnection $tcpConnection): void
    {
        $maxPackageSize = (int)$this->getSettings(Constants::OPTION_PACKAGE_MAX_LENGTH, 0);
        if ($maxPackageSize <= 0) {
            $maxPackageSize = (int)$this->getSettings('max_package_size', 0);
        }
        if ($maxPackageSize > 0) {
            $tcpConnection->maxPackageSize = $maxPackageSize;
        }
    }
}