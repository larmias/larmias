<?php

declare(strict_types=1);

namespace Larmias\Client\Traits;

use Larmias\Client\AsyncConnection;
use Larmias\Client\Constants;
use Larmias\Client\Runtime;
use Larmias\Client\TcpClient;
use Larmias\Contracts\Client\AsyncConnectionInterface;
use RuntimeException;
use SplQueue;
use stdClass;
use Throwable;

/**
 * @mixin TcpClient
 */
trait AsyncTcp
{
    protected AsyncConnection $asyncConn;

    /** @var SplQueue<array<string, mixed>> */
    protected SplQueue $sendQueue;

    /** @var array<int, array{match: null|callable, complete: callable}> Pending reads in registration order. */
    protected array $eventQueue = [];

    protected bool $isWait = false;

    protected bool $suppressCloseEvent = false;

    protected bool $cleaningUpAsync = false;

    protected ?int $sendTimerId = null;

    protected bool $asyncSendFailed = false;

    private int $nextReadId = 0;

    /**
     * Buffered pull reads may arrive before the coroutine registers its next waiter.
     * @var null|SplQueue<mixed>
     */
    private ?SplQueue $received = null;

    private bool $readEof = false;

    /**
     * 当前连接是否已工作在异步模式。
     * 模式在建立异步连接时确定，之后不再随协程上下文变化，
     * 否则 send()/recv() 会与已注册的事件循环监听争抢同一个 socket。
     */
    public function isAsync(): bool
    {
        return isset($this->asyncConn);
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function asyncSend(string $data, array $options = []): false|int
    {
        if (! isset($this->sendQueue) || ! $this->isConnected()) {
            return false;
        }

        $rawData = (bool) ($options['rawData'] ?? false);
        if (! $rawData && $this->protocol) {
            try {
                $data = $this->protocol->pack($data);
            } catch (Throwable) {
                return false;
            }
            if ($data === '') {
                return false;
            }
        }

        $length = strlen($data);
        if ($length <= 0) {
            return false;
        }

        // 打包在入队前完成，AsyncConnection 只负责把已编码字节写入缓冲
        $options['data'] = $data;
        $options['rawData'] = true;
        $this->sendQueue->enqueue($options);
        $this->flushSendQueue();

        return $length;
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function asyncRecv(array $options = []): mixed
    {
        $match = $options['match'] ?? null;
        if ($match !== null && ! is_callable($match)) {
            throw new RuntimeException('The "match" option of recv() must be callable');
        }

        if ($this->received !== null && ! $this->received->isEmpty()) {
            [$found, $data] = $this->shiftReceived($match);
            if ($found) {
                if (isset($options['success'])) {
                    $options['success']($data);
                    return null;
                }
                return $data;
            }
        }
        if (! isset($this->asyncConn) || ($this->received === null && ! $this->isConnected())) {
            return $this->readEof ? '' : false;
        }

        $coroutine = Runtime::getCoroutine();
        $isCo = $this->isCo() && ! isset($options['success']);
        $result = null;
        if ($isCo) {
            $coId = $coroutine->id();
            $cb = function (mixed $data) use (&$result, $coroutine, $coId): void {
                $result = $data;
                $coroutine->resume($coId);
            };
        } else {
            $success = $options['success'] ?? null;
            $cb = function (mixed $data) use ($success): void {
                if ($success !== null) {
                    $this->invokeRecvCallback($success, $data);
                }
            };
        }

        $id = $this->nextReadId++;
        $timer = Runtime::getTimer();
        $timerRef = new stdClass();
        $timerRef->id = null;
        $timedOut = false;
        $complete = function (mixed $data) use ($id, $cb, $timer, $timerRef): void {
            if (! $this->removeWaiter($id)) {
                return;
            }
            if ($timerRef->id !== null) {
                $timer->del((int) $timerRef->id);
            }
            $cb($data);
        };
        $this->eventQueue[$id] = ['match' => $match, 'complete' => $complete];
        $timeout = (float) ($options['timeout'] ?? $this->options['recv_timeout']);
        if ($timeout > 0 && $timer !== null) {
            $timerRef->id = $timer->after(max(1, (int) ceil($timeout * 1000)), static function () use ($complete, $timerRef, &$timedOut): void {
                $timerRef->id = null;
                $timedOut = true;
                $complete(false);
            });
        }

        if ($isCo) {
            try {
                $coroutine->yield();
            } finally {
                // The scheduler can cancel a suspended read before data or timeout arrives.
                if ($this->removeWaiter($id) && $timerRef->id !== null) {
                    $timer->del((int) $timerRef->id);
                }
            }
            if ($timedOut && $this->received !== null) {
                throw new RuntimeException('Response read timed out');
            }
        }

        return $isCo && $result === null && $this->received !== null ? false : $result;
    }

    protected function initAsyncConnection(): void
    {
        if (! $this->shouldUseAsync()) {
            return;
        }

        // 重连时先清理旧的监听、定时器和挂起等待者
        $this->cleanupAsyncConnection();

        $this->sendQueue = new SplQueue();
        $this->received = ! empty($this->options['buffered_recv']) ? new SplQueue() : null;
        $this->readEof = false;
        $this->eventQueue = [];
        $this->isWait = false;
        $this->asyncSendFailed = false;

        $this->socket->setOptions([
            'blocking' => false,
            'read_buffer_size' => 0,
        ]);

        $connection = AsyncConnection::make(Runtime::getEventLoop(), $this->socket);
        $connection->setOptions([
            'protocol' => $this->options['protocol'],
            'max_package_size' => $this->options['max_package_size'] ?? 0,
        ]);
        $this->asyncConn = $connection;

        $this->asyncConn->on(AsyncConnectionInterface::ON_DATA, function (mixed $data): void {
            // 按注册顺序找第一个匹配的等待者；没有匹配器时等价于“最早的等待者拿下一帧”
            foreach ($this->eventQueue as $waiter) {
                if ($waiter['match'] !== null && ! $this->isMatched($waiter['match'], $data)) {
                    continue;
                }
                ($waiter['complete'])($data);
                return;
            }

            if ($this->received !== null) {
                $this->received->enqueue($data);
            } else {
                $this->fireEvent(Constants::EVENT_DATA, $data);
            }
        });

        if ($this->received !== null) {
            $this->asyncConn->on(AsyncConnection::ON_EOF, function (): void {
                $this->readEof = true;
            });
        }

        $this->asyncConn->on(AsyncConnection::ON_ERROR, function (Throwable $e): void {
            $this->fireEvent(Constants::EVENT_ERROR, $e);
        });

        // 发送门控应当等待写缓冲排空，而不是等待对端回包
        $this->asyncConn->on(AsyncConnectionInterface::ON_BUFFER_DRAIN, function (): void {
            $this->isWait = false;
            $this->flushSendQueue();
        });

        $this->asyncConn->on(AsyncConnection::ON_CLOSE, function (): void {
            if (! $this->suppressCloseEvent) {
                $this->destroy(false);
            }
        });

        $timer = Runtime::getTimer();
        // 只有开启发送门控时才需要重试定时器；否则 asyncSend() 已经同步冲刷，空转的 1ms tick 纯属浪费
        if ($timer && $this->received === null && (bool) $this->options['sync_notify']) {
            $this->sendTimerId = $timer->tick(1, fn () => $this->flushSendQueue());
        }
    }

    /**
     * 按写缓冲排空节奏投递发送队列.
     * @param bool $force 忽略写缓冲门控，把队列全部交给底层连接（关闭前使用，否则排队的数据会被丢弃）
     */
    protected function flushSendQueue(bool $force = false): void
    {
        if (! isset($this->sendQueue, $this->asyncConn) || ! $this->isConnected()) {
            return;
        }

        $sync = ! $force && (bool) $this->options['sync_notify'];
        while (! $this->sendQueue->isEmpty()) {
            if ($sync && $this->isWait) {
                return;
            }

            $options = $this->sendQueue->dequeue();
            $data = $options['data'];
            if ($sync) {
                $this->isWait = true;
            }

            try {
                $this->asyncConn->send($data, $options);
            } catch (Throwable $e) {
                $this->isWait = false;
                if ($force || $this->cleaningUpAsync) {
                    return;
                }
                $this->handleAsyncSendFailure($e);
                return;
            }

            $this->isWait = $sync && $this->asyncConn->hasPendingWrites();
        }
    }

    /**
     * 异步发送不可恢复错误：只通知一次、关闭连接并唤醒挂起的接收者.
     */
    protected function handleAsyncSendFailure(Throwable $e): void
    {
        if ($this->asyncSendFailed) {
            return;
        }
        $this->asyncSendFailed = true;
        $this->isWait = false;
        if (isset($this->sendQueue)) {
            $this->sendQueue = new SplQueue();
        }
        $this->fireEvent(Constants::EVENT_ERROR, $e);
        if (isset($this->asyncConn)) {
            $this->close();
        }
    }

    /**
     * 连接关闭时唤醒所有挂起的接收者.
     */
    protected function notifyPendingRecv(mixed $data = false): void
    {
        foreach ($this->eventQueue as $waiter) {
            try {
                ($waiter['complete'])($data);
            } catch (Throwable) {
                // 清理阶段不能因为单个回调异常而中断
            }
        }
    }

    /**
     * 异步回调抛出的异常不能进入协议解析路径，否则会被误判成非法帧导致断连.
     */
    protected function invokeRecvCallback(callable $callback, mixed $data): void
    {
        try {
            $callback($data);
        } catch (Throwable $e) {
            try {
                $this->fireEvent(Constants::EVENT_ERROR, $e);
            } catch (Throwable) {
            }
        }
    }

    /**
     * 清理异步连接、定时器与挂起状态
     * @param bool $keepConnection 只注销事件循环监听，保留底层 socket（用于退回同步模式）
     */
    protected function cleanupAsyncConnection(bool $keepConnection = false): void
    {
        if ($this->cleaningUpAsync) {
            return;
        }
        $this->cleaningUpAsync = true;
        try {
            $timer = Runtime::getTimer();
            if ($this->sendTimerId !== null && $timer) {
                $timer->del($this->sendTimerId);
            }
            $this->sendTimerId = null;
            $this->isWait = false;

            if (isset($this->asyncConn)) {
                $connection = $this->asyncConn;
                // 关闭前把排队的数据全部交给底层连接，否则关闭帧会被丢弃或插到未排空的数据前面
                $this->flushSendQueue(true);
                $this->suppressCloseEvent = true;
                try {
                    if ($keepConnection) {
                        $connection->off();
                    } else {
                        $connection->close();
                    }
                } finally {
                    $this->suppressCloseEvent = false;
                }
                unset($this->asyncConn);
            }

            if (isset($this->sendQueue)) {
                $this->sendQueue = new SplQueue();
            }
        } finally {
            $this->cleaningUpAsync = false;
        }
    }

    /**
     * 退回同步模式：注销事件循环监听并唤醒挂起的读取者，但保留底层连接.
     */
    protected function detachAsyncConnection(): void
    {
        // 半解析的帧留在异步协议缓冲里，丢弃后同步读会从帧中部开始而永久失步，
        // 这种状态下拒绝切换，让调用方在帧边界再试
        if (isset($this->asyncConn) && $this->asyncConn->hasPendingInput()) {
            throw new RuntimeException('Cannot switch to sync mode while a frame is partially received');
        }

        $this->cleanupAsyncConnection(true);
        $this->notifyPendingRecv(false);
        // 已收未取的数据要转存到同步队列，否则退回同步模式后这些帧会丢失
        if ($this->received !== null) {
            $count = $this->received->count();
            for ($i = 0; $i < $count; ++$i) {
                $this->dataQueue->enqueue($this->received->dequeue());
            }
        }
        $this->received = null;
        $this->readEof = false;
        $this->eventQueue = [];
    }

    protected function isCo(): bool
    {
        return Runtime::isCo();
    }

    /**
     * 按配置与运行时判断是否应该建立异步连接。
     * async 为 null 表示自动：仅当存在事件循环、定时器并处于协程中才启用。
     * 没有定时器时异步读无法超时，会永久挂起，因此一律退回同步模式。
     */
    protected function shouldUseAsync(): bool
    {
        if (Runtime::getEventLoop() === null || Runtime::getTimer() === null) {
            return false;
        }

        return $this->options['async'] ?? $this->isCo();
    }

    /**
     * 从缓冲队列取出第一帧匹配的数据，其余帧保持原有顺序.
     * @return array{0: bool, 1: mixed}
     */
    private function shiftReceived(?callable $match): array
    {
        if ($this->received === null || $this->received->isEmpty()) {
            return [false, null];
        }

        if ($match === null) {
            return [true, $this->received->dequeue()];
        }

        $pending = [];
        $matched = null;
        $found = false;
        $count = $this->received->count();
        for ($i = 0; $i < $count; ++$i) {
            $item = $this->received->dequeue();
            if (! $found && $this->isMatched($match, $item)) {
                $matched = $item;
                $found = true;
                continue;
            }
            $pending[] = $item;
        }
        foreach ($pending as $item) {
            $this->received->enqueue($item);
        }

        return [$found, $matched];
    }

    private function removeWaiter(int $id): bool
    {
        if (! isset($this->eventQueue[$id])) {
            return false;
        }
        unset($this->eventQueue[$id]);

        return true;
    }
}
