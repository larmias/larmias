<?php

declare(strict_types=1);

namespace Larmias\Engine\WorkerMan;

use Larmias\Contracts\ProtocolInterface;
use Larmias\Engine\Constants;
use Larmias\Engine\Worker as BaseWorker;
use Larmias\Engine\Timer;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\WorkerMan\Protocol\ProtocolAdapter;
use Throwable;
use function Larmias\Support\format_exception;
use function is_string;
use function is_subclass_of;
use function method_exists;

class EngineWorker extends BaseWorker
{
    /**
     * @var Worker
     */
    protected Worker $worker;

    /**
     * @return void
     */
    public function initialize(): void
    {
        $this->worker = $this->makeWorker($this->getMakeWorkerConfig());
    }

    /**
     * @param Worker $worker
     * @return void
     */
    public function onWorkerStart(Worker $worker): void
    {
        try {
            ProtocolAdapter::activateWorker($worker);
            $this->run($worker->id);
            if ($this->hasListen(Event::ON_WORKER_HANDLE)) {
                $processTickInterval = max(1, (int)$this->getSettings(Constants::OPTION_PROCESS_TICK_INTERVAL, 1));
                Timer::tick($processTickInterval, function () {
                    $this->trigger(Event::ON_WORKER_HANDLE, [$this]);
                });
            }
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @return void
     * @throws Throwable
     */
    public function onWorkerStop(): void
    {
        try {
            $this->stop();
        } catch (Throwable $e) {
            // 停机阶段不能再走 handleException（其内部 Worker::stopAll 会重新触发 onWorkerStop 造成递归）
            Worker::log(format_exception($e));
        }
    }

    /**
     * @return array
     */
    protected function getMakeWorkerConfig(): array
    {
        return $this->getSettings();
    }

    /**
     * @param array $config
     * @return Worker
     */
    public function makeWorker(array $config = []): Worker
    {
        $context = $config[Constants::OPTION_RAW_CONTEXT] ?? [];
        if (!empty($config[Constants::OPTION_BACKLOG])) {
            $context['socket']['backlog'] = $config[Constants::OPTION_BACKLOG];
        }

        $worker = new Worker($config['listen'] ?? null, $context);

        $protocol = $config[Constants::OPTION_PROTOCOL] ?? null;
        if ($protocol instanceof ProtocolInterface || (is_string($protocol) && is_subclass_of($protocol, ProtocolInterface::class))) {
            ProtocolAdapter::setProtocol($protocol);
            ProtocolAdapter::bindWorker($worker, $protocol);
            $config[Constants::OPTION_PROTOCOL] = ProtocolAdapter::class;
        }

        $propertyMap = [
            'count' => Constants::OPTION_WORKER_NUM,
            'user' => Constants::OPTION_USER,
            'group' => Constants::OPTION_GROUP,
            'reusePort' => Constants::OPTION_REUSE_PORT,
            'transport' => Constants::OPTION_TRANSPORT,
            'reloadable' => 'reloadable',
            'protocol' => 'protocol',
        ];

        foreach ($propertyMap as $property => $key) {
            if (isset($config[$key])) {
                if ($key == Constants::OPTION_WORKER_NUM) {
                    $config[$key] = intval($config[$key]);
                }
                $worker->{$property} = $config[$key];
            }
        }

        $workerName = $this->getWorkerConfig()->getName();
        if ($workerName !== '') {
            $worker->name = $workerName;
        }

        return $this->workerBind($worker, $this);
    }

    /**
     * @param Worker $worker
     * @param object|string $instance
     * @return Worker
     */
    public function workerBind(Worker $worker, object|string $instance): Worker
    {
        $callbackMap = [
            'onWorkerStart' => 'onWorkerStart',
            'onConnect' => 'onConnect',
            'onMessage' => 'onMessage',
            'onClose' => 'onClose',
            'onError' => 'onError',
            'onBufferFull' => 'onBufferFull',
            'onBufferDrain' => 'onBufferDrain',
            'onWorkerStop' => 'onWorkerStop',
            'onWebSocketConnect' => 'onWebSocketConnect',
            'onWebSocketClose' => 'onWebSocketClose',
        ];

        foreach ($callbackMap as $name => $method) {
            if (method_exists($instance, $method)) {
                $worker->{$name} = [$instance, $method];
            }
        }

        return $worker;
    }

    /**
     * @return int
     */
    public function getType(): int
    {
        return $this->getWorkerConfig()->getType();
    }

    /**
     * 进程级异常，停止当前 worker 并以非 0 退出码记录日志
     * @param Throwable $e
     * @return void
     */
    public function handleException(Throwable $e): void
    {
        Worker::stopAll(250, format_exception($e));
    }

    /**
     * 连接/消息级异常，仅记录日志，不停止 worker
     * @param Throwable $e
     * @return void
     */
    public function logException(Throwable $e): void
    {
        Worker::log(format_exception($e));
    }
}