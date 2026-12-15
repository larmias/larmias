<?php

declare(strict_types=1);

namespace Larmias\Client;

use Larmias\Client\Traits\AsyncTcp;
use Larmias\Client\Traits\Protocol;
use Larmias\Contracts\Client\SocketInterface;
use Larmias\Support\Traits\HasEvents;
use Closure;
use RuntimeException;
use SplQueue;
use Throwable;

class TcpClient
{
    use HasEvents, Protocol, AsyncTcp;

    private bool $connectionOpen = false;

    /** @var array */
    protected array $options = [
        'host' => '127.0.0.1',
        'port' => 2000,
        'ping_interval' => 0,
        'ping_data' => 'PING',
        'pong_data' => 'PONG',
        'ping_handler' => null,
        'ping_timeout' => 1.0,
        'auto_connect' => false,
        'break_reconnect' => false,
        'sync_notify' => true,
        'timeout' => 3,
        'event' => [],
        'async' => false,
        'protocol' => null,
        'wait_sleep' => 0.01,
        'send_timeout' => 0,
        'recv_timeout' => 0,
        'ssl' => false,
    ];

    /** @var SplQueue */
    protected SplQueue $dataQueue;

    /** @var SocketInterface */
    protected SocketInterface $socket;

    /** @var bool */
    protected bool $lastPongMatched = false;

    /**
     * @param array $options
     */
    public function __construct(array $options = [])
    {
        $this->socket = $this->createSocket();
        $this->dataQueue = new SplQueue();
        $this->setOptions($options);
        foreach ($this->options['event'] as $event => $callback) {
            $this->on($event, $callback);
        }
        if ($this->options['auto_connect']) {
            $this->connect();
        }
    }

    /**
     * 创建底层 socket（子类可覆盖以便注入自定义实现）
     * @return SocketInterface
     */
    protected function createSocket(): SocketInterface
    {
        return new Socket();
    }

    /**
     * @return bool
     */
    public function connect(): bool
    {
        if (!$this->isConnected()) {
            $this->socket->connect($this->options['host'], $this->options['port'], $this->options['timeout']);
            $this->connectionOpen = true;
            $this->initAsyncConnection();
            $this->onConnectAfter();
            $this->fireEvent(Constants::EVENT_CONNECT, $this);
            $this->startPing();
        }
        return $this->isConnected();
    }

    /**
     * 发送数据
     * @param string $data
     * @param array $options
     * @return int|false
     */
    public function send(string $data, array $options = []): int|false
    {
        if ($this->isAsync()) {
            return $this->asyncSend($data, $options);
        }

        if (!$this->isConnected()) {
            $this->destroy(false);
            return false;
        }

        $rawData = $options['rawData'] ?? false;
        if (!$rawData && $this->protocol) {
            $data = $this->protocol->pack($data);
            if ($data === '') {
                return false;
            }
        }

        $total = strlen($data);
        if ($total <= 0) {
            return false;
        }

        $timeout = (float)($options['timeout'] ?? ($this->options['send_timeout'] ?: $this->options['timeout']));
        $deadline = $timeout > 0 ? microtime(true) + $timeout : 0.0;
        $written = 0;
        while ($written < $total) {
            if (!$this->isConnected()) {
                $this->destroy(false);
                return false;
            }

            // 每次只发送尚未写入的部分，否则部分写会造成数据重复
            $result = $this->socket->send(substr($data, $written));
            if ($result === false || $result === 0) {
                if ($deadline > 0 && microtime(true) >= $deadline) {
                    $this->destroy(false);
                    return false;
                }
                $this->sleep();
                continue;
            }

            $written += $result;
        }

        return $written;
    }

    /**
     * @param array $options 支持 timeout / length / success / match
     * @return mixed
     * @throws Throwable
     */
    public function recv(array $options = []): mixed
    {
        if ($this->isAsync()) {
            return $this->asyncRecv($options);
        }

        if (!$this->isConnected()) {
            $this->destroy(false);
            return false;
        }

        $length = (int)($options['length'] ?? 65535);
        $timeout = (float)($options['timeout'] ?? $this->options['recv_timeout']);
        $deadline = $timeout > 0 ? hrtime(true) / 1e9 + $timeout : null;
        $match = $options['match'] ?? null;
        if ($match !== null && !is_callable($match)) {
            throw new RuntimeException('The "match" option of recv() must be callable');
        }

        while ($this->waitForFrame($length, $deadline)) {
            $result = $this->dataDequeue();
            if ($match === null || $this->isMatched($match, $result)) {
                if (isset($options['success'])) {
                    return $options['success']($result);
                }
                return $result;
            }
            // 不属于当前读取者的帧交给事件订阅方；拉取模式下无人订阅时按丢弃处理
            $this->fireEvent(Constants::EVENT_DATA, $result);
        }

        return false;
    }

    /**
     * 等待至少一帧进入接收队列
     * @param int $length
     * @param float|null $deadline
     * @return bool false 表示超时或连接已断开
     * @throws Throwable
     */
    protected function waitForFrame(int $length, ?float $deadline): bool
    {
        while ($this->dataQueue->isEmpty()) {
            if (!$this->isConnected()) {
                $this->destroy(false);
                return false;
            }
            $remaining = $deadline === null ? null : $deadline - hrtime(true) / 1e9;
            if ($remaining !== null && $remaining <= 0) {
                return false;
            }
            $data = $remaining === null
                ? $this->socket->recv($length)
                : $this->recvWithDeadline($length, $remaining);
            if ($data === false || ($data === '' && !$this->socket->isConnected())) {
                $this->destroy(false);
                return false;
            }
            if ($data === '') {
                $delay = (float)$this->options['wait_sleep'];
                if ($deadline !== null) {
                    $delay = min($delay, $deadline - hrtime(true) / 1e9);
                }
                // Swoole timers have millisecond resolution.
                if ($delay >= 0.001 || ($delay > 0 && Runtime::getTimer() === null)) {
                    $this->sleepFor($delay);
                }
                continue;
            }
            $this->protocolHandler->handle($data, function (mixed $packageData) {
                $this->dataQueue->enqueue($packageData);
            });
        }

        return true;
    }

    /**
     * 用匹配器判断帧是否属于当前读取者
     * @param callable $match
     * @param mixed $frame
     * @return bool
     */
    protected function isMatched(callable $match, mixed $frame): bool
    {
        try {
            return (bool)$match($frame);
        } catch (Throwable) {
            // 匹配器异常按“不匹配”处理，避免打断读取循环
            return false;
        }
    }

    /**
     * @param string $data
     * @param array $options
     * @return mixed
     * @throws Throwable
     */
    public function sendAndRecv(string $data, array $options = []): mixed
    {
        if ($this->send($data, $options) === false) {
            return false;
        }
        return $this->recv($options);
    }

    /**
     * 关闭连接，不会触发重连；需要"断开并按配置重连"请用 destroy(false)
     * @return bool
     */
    public function close(): bool
    {
        return $this->doDestroy();
    }

    /**
     * @param bool $destroy
     * @return bool
     */
    public function destroy(bool $destroy = true): bool
    {
        $this->doDestroy();
        if (!$destroy && $this->options['break_reconnect']) {
            return $this->reconnect();
        }
        return true;
    }

    /**
     * 关闭连接并清理资源，关闭事件只在这里触发一次
     * @return bool
     */
    protected function doDestroy(): bool
    {
        $connected = $this->connectionOpen;
        $this->connectionOpen = false;
        $this->clearPing();
        $this->cleanupAsyncConnection();
        $this->socket->close();
        $this->dataQueue = new SplQueue();
        unset($this->protocolHandler);
        $this->initProtocolHandler($this->options);
        $this->notifyPendingRecv($this->readEof ? '' : false);
        if ($connected) {
            $this->fireEvent(Constants::EVENT_CLOSE, $this);
        }
        return true;
    }

    /**
     * @return bool
     */
    public function reconnect(): bool
    {
        $this->doDestroy();
        try {
            $result = $this->connect();
        } catch (Throwable) {
            $result = false;
        }
        if ($result) {
            $this->fireEvent(Constants::EVENT_RECONNECT, $this);
        }
        return $result;
    }

    /**
     * @return bool
     * @throws Throwable
     */
    public function ping(): bool
    {
        if ($this->options['ping_handler'] instanceof Closure) {
            return (bool)$this->options['ping_handler']($this);
        }

        $pingData = $this->options['ping_data'];
        if ($pingData instanceof Closure) {
            $pingData = $pingData($this);
        }

        if ($this->send($pingData) === false) {
            return false;
        }

        $pongData = $this->options['pong_data'];
        if ($pongData instanceof Closure) {
            $pongData = $pongData($this);
        }

        if ($this->isAsync() && !$this->isCo()) {
            // 回调模式下无法同步等待结果，至少把响应交给回调比对，不要丢弃
            $this->recv(['success' => function (mixed $data) use ($pongData): void {
                $this->lastPongMatched = $data === $pongData;
            }]);
            return true;
        }

        return $this->recv(['timeout' => $this->options['ping_timeout']]) === $pongData;
    }

    /**
     * @return bool
     */
    public function isLastPongMatched(): bool
    {
        return $this->lastPongMatched;
    }

    /**
     * @param array $options
     * @return self
     */
    public function setOptions(array $options = []): self
    {
        $wasAsync = $this->isAsync();
        $this->options = array_merge($this->options, $options);
        $this->initProtocolHandler($this->options);

        // 异步模式下数据解析由 AsyncConnection 承担，协议变更必须同步过去，
        // 否则像 WebSocket 握手完成后才设置的协议永远不生效
        if (isset($this->asyncConn) && array_key_exists('protocol', $options)) {
            $this->asyncConn->setOptions([
                'protocol' => $this->options['protocol'],
                'max_package_size' => (int)($this->options['max_package_size'] ?? 0),
            ]);
        }

        // 透传底层 socket 需要的选项，避免在 TcpClient 与 Socket 之间重复配置
        $socketOptions = array_intersect_key($options, array_flip([
            'ssl', 'context', 'rw_timeout', 'blocking', 'read_buffer_size', 'write_buffer_size',
        ]));
        $shouldAsync = $this->shouldUseAsync();
        if ($this->connectionOpen && !$wasAsync && $shouldAsync) {
            $this->initAsyncConnection();
        } elseif ($wasAsync && !$shouldAsync) {
            // 退回同步模式必须注销事件循环监听，否则异步与同步两条路径会争抢同一个 socket
            $this->detachAsyncConnection();
            $this->socket->setOptions(['blocking' => true]);
        }
        if ($socketOptions) {
            $this->socket->setOptions($socketOptions);
        }

        return $this;
    }

    /**
     * @return array
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * @return bool
     */
    public function isConnected(): bool
    {
        return $this->socket->isConnected();
    }

    /**
     * @return mixed
     */
    public function dataDequeue(): mixed
    {
        return $this->dataQueue->isEmpty() ? null : $this->dataQueue->dequeue();
    }

    /**
     * 连接是否空闲：没有残留帧、挂起读取和待发送数据，可安全归还连接池
     * @return bool
     */
    public function isIdle(): bool
    {
        if (!isset($this->asyncConn)) {
            // 协议解析器里可能残留未拼完的半帧，这样的连接不能归还连接池
            return $this->dataQueue->isEmpty()
                && (!isset($this->protocolHandler) || !$this->protocolHandler->hasPendingBuffer());
        }

        return $this->eventQueue === []
            && ($this->received === null || $this->received->isEmpty())
            && $this->sendQueue->isEmpty()
            && !$this->asyncConn->hasPendingInput();
    }

    /**
     * 将外部已读取的数据喂给协议处理器（例如 WebSocket 握手后剩余的字节）
     */
    public function pushData(string $data): void
    {
        if ($data === '') {
            return;
        }

        if (isset($this->asyncConn)) {
            $this->asyncConn->pushData($data);
            return;
        }

        $this->protocolHandler->handle($data, function (mixed $packageData): void {
            $this->dataQueue->enqueue($packageData);
        });
    }

    /**
     * @return SocketInterface
     */
    public function getSocket(): SocketInterface
    {
        return $this->socket;
    }

    /**
     * @return void
     */
    protected function startPing(): void
    {
        $timer = Runtime::getTimer();
        if (!$this->options['ping_interval'] || !$timer) {
            return;
        }
        $this->clearPing();
        $this->options['ping_interval_id'] = $timer->tick($this->options['ping_interval'], function () {
            $this->ping();
            if (!$this->isConnected()) {
                $this->destroy(false);
            }
        });
    }

    /**
     * @return void
     */
    protected function clearPing(): void
    {
        $timer = Runtime::getTimer();
        if (isset($this->options['ping_interval_id']) && $timer) {
            $timer->del($this->options['ping_interval_id']);
            unset($this->options['ping_interval_id']);
        }
    }

    public function __destruct()
    {
        $this->destroy();
    }

    /**
     * @return void
     */
    protected function onConnectAfter(): void
    {
    }

    protected function sleep(): void
    {
        $this->sleepFor((float)$this->options['wait_sleep']);
    }

    private function sleepFor(float $seconds): void
    {
        // 没有 Timer 时 Runtime::sleep() 是空操作，会退化成忙等
        if (Runtime::getTimer() === null) {
            if ($seconds > 0) {
                usleep((int)($seconds * 1000000));
            }
            return;
        }
        Runtime::sleep($seconds);
    }

    /**
     * 只为单次读取设置截止时间，读完后还原，不依赖具体 Socket 实现
     * @param int $length
     * @param float $remaining
     * @return string|false
     */
    private function recvWithDeadline(int $length, float $remaining): string|false
    {
        $resource = $this->socket->exportResource();
        if (!is_resource($resource)) {
            return $this->socket->recv($length);
        }

        $configured = (float)($this->options['rw_timeout'] ?? 0);
        $timeout = $configured > 0 ? $configured : (float)ini_get('default_socket_timeout');
        $limit = $timeout > 0 ? min($remaining, $timeout) : $remaining;
        $microseconds = max(1, (int)ceil($limit * 1000000));
        stream_set_timeout($resource, intdiv($microseconds, 1000000), $microseconds % 1000000);

        try {
            return $this->socket->recv($length);
        } finally {
            // 只还原显式配置过的 rw_timeout；否则会给原本未设置超时的 socket 装上 default_socket_timeout
            if ($configured > 0 && is_resource($resource)) {
                $seconds = (int)$configured;
                stream_set_timeout($resource, $seconds, (int)(($configured - $seconds) * 1000000));
            }
        }
    }
}
