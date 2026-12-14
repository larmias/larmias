<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole;

use Larmias\Contracts\Tcp\ConnectionInterface;
use Larmias\Engine\Constants;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Timer;
use Throwable;
use WeakMap;
use function max;
use function str_starts_with;

abstract class Server extends Worker
{
    /**
     * @var WeakMap<ConnectionInterface,int>
     */
    protected WeakMap $connectionMap;

    /**
     * 连接心跳状态
     * @var WeakMap<ConnectionInterface, array{last:int, processing:bool}>
     */
    protected WeakMap $heartbeatMap;

    /**
     * @var bool
     */
    protected bool $running = true;

    /**
     * @var int
     */
    protected int $heartbeatCheckTimerId = 0;

    /**
     * @return void
     */
    public function initServer(): void
    {
        // 服务器实现依赖 Waiter/Channel 等协程组件，非协程子进程无法运行
        if (Coroutine::getCid() < 0) {
            throw new RuntimeException('Swoole server workers must run in coroutine context, keep "enable_coroutine" enabled.');
        }
        $this->connectionMap = new WeakMap();
        $this->heartbeatMap = new WeakMap();
        $this->initWaiter();
        $this->waiter->setErrorHandler(fn (Throwable $e) => $this->printException($e));
    }

    /**
     * @return array
     */
    public function getServerSettings(): array
    {
        $settings = $this->getSettings();
        $serverSettings = [];
        $settingMap = [
            'enable_reuse_port' => Constants::OPTION_REUSE_PORT,
            'package_max_length' => Constants::OPTION_PACKAGE_MAX_LENGTH,
            'backlog' => Constants::OPTION_BACKLOG,
        ];

        foreach ($settingMap as $key => $opt) {
            if (isset($settings[$opt])) {
                $serverSettings[$key] = $settings[$opt];
            }
        }

        foreach ($settings as $key => $value) {
            if (str_starts_with($key, 'swoole_')) {
                $serverSettings[substr($key, 7)] = $value;
            }
        }

        return $serverSettings;
    }

    /**
     * @param ConnectionInterface $connection
     * @return void
     */
    public function join(ConnectionInterface $connection): void
    {
        if (!isset($this->connectionMap)) {
            return;
        }

        if (isset($this->connectionMap[$connection])) {
            return;
        }

        $this->connectionMap[$connection] = $connection->getId();
    }

    /**
     * @return void
     */
    public function startHeartbeatCheck(): void
    {
        if (!$this->isOpenHeartbeatCheck() || !isset($this->heartbeatMap)) {
            return;
        }
        $checkInterval = max(1, (int)$this->getSettings('heartbeat_check_interval', 60));
        $idleTime = max(1, (int)$this->getSettings('heartbeat_idle_time', $checkInterval * 2));
        $ignoreProcessing = (bool)$this->getSettings('heartbeat_ignore_processing', true);
        $this->heartbeatCheckTimerId = Timer::tick($checkInterval * 1000, function () use ($ignoreProcessing, $idleTime) {
            if (!isset($this->heartbeatMap)) {
                return;
            }
            $nowTime = time();
            $idleConnections = [];
            foreach ($this->heartbeatMap as $connection => $meta) {
                if ($meta['last'] <= 0) {
                    continue;
                }

                if ($ignoreProcessing && $meta['processing']) {
                    continue;
                }

                if ($nowTime - $meta['last'] > $idleTime) {
                    $idleConnections[] = $connection;
                }
            }
            foreach ($idleConnections as $connection) {
                $this->closeConnection($connection);
            }
        });
    }

    /**
     * 标记连接开始处理并刷新心跳时间
     * @param ConnectionInterface $connection
     * @return void
     */
    public function connHeartbeatCheck(ConnectionInterface $connection): void
    {
        if (!$this->isOpenHeartbeatCheck() || !isset($this->heartbeatMap)) {
            return;
        }

        $this->heartbeatMap[$connection] = ['last' => time(), 'processing' => true];
        $this->join($connection);
    }

    /**
     * 登记空闲连接（如刚建立、尚未收到数据）
     * @param ConnectionInterface $connection
     * @return void
     */
    public function trackIdleConnection(ConnectionInterface $connection): void
    {
        if (!$this->isOpenHeartbeatCheck() || !isset($this->heartbeatMap) || isset($this->heartbeatMap[$connection])) {
            return;
        }

        $this->heartbeatMap[$connection] = ['last' => time(), 'processing' => false];
    }

    /**
     * 标记连接处理完成
     * @param ConnectionInterface $connection
     * @return void
     */
    public function markConnectionProcessed(ConnectionInterface $connection): void
    {
        if (!isset($this->heartbeatMap[$connection])) {
            return;
        }

        // 处理结束时重新开始计空闲，避免长请求刚结束就被心跳判定超时
        $this->heartbeatMap[$connection] = ['last' => time(), 'processing' => false];
    }

    /**
     * @return bool
     */
    public function isOpenHeartbeatCheck(): bool
    {
        return (bool)$this->getSettings('open_heartbeat_check', false);
    }

    /**
     * @return void
     */
    public function onServerStart(): void
    {
    }

    /**
     * @return void
     */
    public function onServerShutdown(): void
    {
    }

    /**
     * @return bool
     */
    public function isRunning(): bool
    {
        return $this->running;
    }

    /**
     * @return void
     */
    public function start(): void
    {
        $this->startHeartbeatCheck();
        $this->onServerStart();
    }

    /**
     * @return void
     */
    public function shutdown(): void
    {
        $this->onServerShutdown();
        $this->running = false;
        $this->heartbeatCheckTimerId && Timer::clear($this->heartbeatCheckTimerId);
        if (isset($this->connectionMap)) {
            $connections = [];
            foreach ($this->connectionMap as $connection => $id) {
                $connections[] = $connection;
            }
            foreach ($connections as $connection) {
                $this->closeConnection($connection);
            }
            unset($this->connectionMap);
        }
        unset($this->heartbeatMap);
    }

    /**
     * @param ConnectionInterface $connection
     * @return void
     */
    public function closeConnection(ConnectionInterface $connection): void
    {
        $connection->close();
        if (isset($this->connectionMap)) {
            unset($this->connectionMap[$connection]);
        }
        if (isset($this->heartbeatMap)) {
            unset($this->heartbeatMap[$connection]);
        }
    }

    /**
     * 构造阶段初始化，确保共享内存对象在 fork 之前创建
     * @return void
     */
    protected function initialize(): void
    {
        if (method_exists($this, 'initIdGenerator')) {
            $this->initIdGenerator();
        }
    }
}