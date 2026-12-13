<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Client;

use Larmias\SharedMemory\Client\Command\AsyncCommand;
use Throwable;
use function call_user_func;
use function is_string;

class Queue extends AsyncCommand
{
    /**
     * @param array $data
     * @return void
     */
    protected function onMessage(array $data): void
    {
        $type = $data['type'] ?? null;
        $queue = $data['queue'] ?? null;
        if (!is_string($type) || !is_string($queue)) {
            return;
        }

        $callback = $this->callbacks[$type][$queue] ?? null;
        if ($type !== 'consume') {
            if ($callback) {
                call_user_func($callback, $data['data'] ?? null);
            }
            return;
        }

        $token = isset($data['token']) && is_string($data['token']) ? $data['token'] : '';
        if (!$callback) {
            if ($token !== '') {
                $this->ack($token);
            }
            return;
        }

        try {
            call_user_func($callback, $data['data'] ?? null, $token);
            if ($token !== '') {
                $this->ack($token);
            }
        } catch (Throwable) {
            if ($token !== '') {
                $this->nack($token);
            }
        }
    }

    /**
     * @param string $queue
     * @param callable $callback
     * @return bool
     */
    public function addConsumer(string $queue, callable $callback): bool
    {
        $this->callbacks['consume'][$queue] = $callback;
        return $this->conn->sendCommand('queue:addConsumer', [$queue]);
    }

    /**
     * @param string $queue
     * @return bool
     */
    public function delConsumer(string $queue): bool
    {
        $result = $this->conn->sendCommand('queue:delConsumer', [$queue]);
        unset($this->callbacks['consume'][$queue]);
        return $result;
    }

    /**
     * @param string $queue
     * @return bool
     */
    public function hasConsumer(string $queue): bool
    {
        return $this->conn->sendCommand('queue:hasConsumer', [$queue]);
    }

    /**
     * @param string $token
     * @return bool
     */
    public function ack(string $token): bool
    {
        return $this->conn->sendCommand('queue:ack', [$token]);
    }

    /**
     * @param string $token
     * @return bool
     */
    public function nack(string $token): bool
    {
        return $this->conn->sendCommand('queue:nack', [$token]);
    }
}
