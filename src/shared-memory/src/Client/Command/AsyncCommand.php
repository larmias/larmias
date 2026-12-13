<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Client\Command;

use Larmias\Client\Constants;
use Larmias\SharedMemory\Client\Connection;
use Larmias\SharedMemory\Message\Result;
use Throwable;
use function is_array;

abstract class AsyncCommand
{
    /**
     * @var array
     */
    protected array $callbacks = [];

    /**
     * @var Connection
     */
    protected Connection $conn;

    /**
     * @param array $options
     */
    public function __construct(array $options = [])
    {
        $options['async'] = true;
        $options['sync_notify'] = false;
        $options['event'] = array_merge($options['event'] ?? [], [
            Constants::EVENT_CONNECT => fn(Connection $conn) => $this->onConnect($conn)
        ]);
        $this->conn = new Connection($options);
    }

    /**
     * @param Connection $conn
     * @return void
     */
    protected function onConnect(Connection $conn): void
    {
        $conn->on(Constants::EVENT_DATA, function (mixed $data) {
            try {
                $result = Result::parse($data);
            } catch (Throwable) {
                // 非结果帧（例如服务端错误帧）直接忽略，避免中断事件循环
                return;
            }
            if (!$result->success || !is_array($result->data) || !isset($result->data['type'])) {
                return;
            }
            $this->onMessage($result->data);
        });
    }

    /**
     * @param array $data
     * @return void
     */
    abstract protected function onMessage(array $data): void;

    /**
     * @return bool
     */
    public function close(): bool
    {
        $this->callbacks = [];
        $this->conn->destroy();
        return true;
    }
}