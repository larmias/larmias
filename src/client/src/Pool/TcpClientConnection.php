<?php

declare(strict_types=1);

namespace Larmias\Client\Pool;

use Larmias\Client\Runtime;
use Larmias\Client\TcpClient;
use Larmias\Pool\Connection as BaseConnection;
use Throwable;

use function is_array;
use function is_callable;

class TcpClientConnection extends BaseConnection
{
    protected TcpClient $client;

    /**
     * @var array<string, mixed>
     */
    protected array $config = [];

    /**
     * @var bool 已发出请求但还没收到响应
     */
    protected bool $awaitingReply = false;

    /**
     * @var bool 连接已被判定为脏（读取失败等），必须销毁重建
     */
    protected bool $broken = false;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config = [])
    {
        $this->config = array_merge($this->config, $config);
        $this->config['auto_connect'] = false;
        $this->config['break_reconnect'] = false;
        $this->config['ping_interval'] = 0;
        $this->config['event'] = [];
        // 只有「事件循环 + 定时器 + 当前在协程里」三个条件都满足时才走异步：
        // 缺定时器时异步读无法超时；不在协程里时 recv() 不等待，会直接返回 null
        $this->config['async'] ??= Runtime::getEventLoop() !== null
            && Runtime::getTimer() !== null
            && Runtime::isCo();
    }

    /**
     * @param array<int, mixed> $arguments
     * @return mixed
     * @throws Throwable
     */
    public function __call(string $name, array $arguments)
    {
        $deferred = $this->supportsDeferredCallback($name, $arguments);
        $completed = false;
        if ($deferred) {
            $index = $this->deferredOptionsIndex($name);
            $success = $arguments[$index]['success'];
            $arguments[$index]['success'] = function (mixed $result) use ($success, &$completed): mixed {
                $completed = true;
                $this->finishDeferredRecv($result);
                return $success($result);
            };
            $this->awaitingReply = true;
        }

        try {
            $result = $this->client->{$name}(...$arguments);
        } catch (Throwable $e) {
            $this->broken = true;
            $this->awaitingReply = false;
            throw $e;
        }

        if ($deferred) {
            if (! $completed && $result === false) {
                $this->finishDeferredRecv($result);
            }
            return $result;
        }

        if ($name === 'send') {
            $this->awaitingReply = $result !== false;
        } elseif ($name === 'recv' || $name === 'sendAndRecv') {
            $this->awaitingReply = false;
            // 读取失败/超时后连接上可能还有迟到响应，必须销毁而不是归还
            if ($result === false) {
                $this->broken = true;
            }
        }

        return $result;
    }

    public function connect(): bool
    {
        $this->client = new TcpClient($this->config);
        $this->awaitingReply = false;
        $this->broken = false;

        return $this->client->connect();
    }

    /**
     * 归还前判断连接是否"干净"：已连接、没有在途请求、没有残留帧、挂起读取或待发送数据。
     * 不干净的连接由池销毁重建，避免下一个借用者读到上一个人的数据。
     */
    public function reset(): bool
    {
        if ($this->broken || $this->awaitingReply) {
            return false;
        }

        return $this->client->isConnected() && $this->client->isIdle();
    }

    public function isConnected(): bool
    {
        return $this->client->isConnected();
    }

    /**
     * 池健康检查只判断连接是否存活，不再往业务协议流里注入 PING 帧.
     */
    public function ping(): bool
    {
        return $this->client->isConnected();
    }

    public function close(): bool
    {
        return $this->client->close();
    }

    public function getRawConnection(): TcpClient
    {
        return $this->client;
    }

    /**
     * 本次调用是否为异步回调读取：返回时响应尚未到达，租约不能立即消费.
     * @param array<int, mixed> $arguments
     */
    public function supportsDeferredCallback(string $name, array $arguments): bool
    {
        $index = $this->deferredOptionsIndex($name);
        if ($index === null || ! isset($this->client)) {
            return false;
        }
        $options = $arguments[$index] ?? null;

        return is_array($options)
            && isset($options['success'])
            && is_callable($options['success'])
            && $this->client->isAsync();
    }

    private function deferredOptionsIndex(string $name): ?int
    {
        return match ($name) {
            'recv' => 0,
            'sendAndRecv' => 1,
            default => null,
        };
    }

    /**
     * 异步读取完成（响应、超时、失败或连接关闭）后更新连接状态
     */
    private function finishDeferredRecv(mixed $result): void
    {
        $this->awaitingReply = false;
        if ($result === false) {
            $this->broken = true;
        }
    }
}
