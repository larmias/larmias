<?php

declare(strict_types=1);

namespace Larmias\Client;

use Closure;
use Larmias\Client\Traits\AsyncTcp;
use Larmias\Client\Traits\Protocol;
use Larmias\Contracts\Client\SocketInterface;
use Larmias\Support\Traits\HasEvents;
use RuntimeException;
use SplQueue;
use Throwable;

class TcpClient
{
    use HasEvents;
    use Protocol;
    use AsyncTcp;

    /** @var array<string, mixed> */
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

    /** @var SplQueue<mixed> */
    protected SplQueue $dataQueue;

    protected SocketInterface $socket;

    protected bool $lastPongMatched = false;

    /**
     * 非协程异步模式下是否有一轮心跳探测等待响应.
     */
    protected bool $pingPending = false;

    /**
     * 连接成功次数，用于判断失败处理期间是否已经完成重连.
     */
    protected int $connectSequence = 0;

    private bool $connectionOpen = false;

    /**
     * @param array<string, mixed> $options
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

    public function __destruct()
    {
        $this->destroy();
    }

    public function connect(): bool
    {
        if (! $this->isConnected()) {
            $connected = $this->socket->connect(
                (string) $this->options['host'],
                (int) $this->options['port'],
                (float) $this->options['timeout']
            );
            if (! $connected) {
                return false;
            }
            $this->connectionOpen = true;
            ++$this->connectSequence;
            $this->initAsyncConnection();
            $this->onConnectAfter();
            $this->fireEvent(Constants::EVENT_CONNECT, $this);
            $this->startPing();
        }
        return $this->isConnected();
    }

    /**
     * 发送数据.
     * @param array<string, mixed> $options
     */
    public function send(string $data, array $options = []): false|int
    {
        if ($this->isAsync()) {
            return $this->asyncSend($data, $options);
        }

        if (! $this->isConnected()) {
            $this->destroy(false);
            return false;
        }

        $rawData = $options['rawData'] ?? false;
        if (! $rawData && $this->protocol) {
            $data = $this->protocol->pack($data);
            if ($data === '') {
                return false;
            }
        }

        $total = strlen($data);
        if ($total <= 0) {
            return false;
        }

        $timeout = (float) ($options['timeout'] ?? ($this->options['send_timeout'] ?: $this->options['timeout']));
        $deadline = $timeout > 0 ? microtime(true) + $timeout : 0.0;
        $written = 0;
        while ($written < $total) {
            if (! $this->isConnected()) {
                $this->destroy(false);
                return false;
            }

            // 每次只发送尚未写入的部分，否则部分写会造成数据重复
            $result = $this->socket->send(substr($data, $written));
            if ($result === false) {
                // false 表示不可恢复的写失败，不能当作暂时不可写重试，也不能从头重发
                $this->destroy(false);
                return false;
            }
            if ($result === 0) {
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
     * @param array<string, mixed> $options 支持 timeout / length / success / match
     * @throws Throwable
     */
    public function recv(array $options = []): mixed
    {
        if ($this->isAsync()) {
            return $this->asyncRecv($options);
        }

        if (! $this->isConnected()) {
            $this->destroy(false);
            return false;
        }

        $length = (int) ($options['length'] ?? 65535);
        $timeout = (float) ($options['timeout'] ?? $this->options['recv_timeout']);
        $deadline = $timeout > 0 ? hrtime(true) / 1e9 + $timeout : null;
        $match = $options['match'] ?? null;
        if ($match !== null && ! is_callable($match)) {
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
     * @param array<string, mixed> $options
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
     * 关闭连接，不会触发重连；需要"断开并按配置重连"请用 destroy(false).
     */
    public function close(): bool
    {
        return $this->doDestroy();
    }

    public function destroy(bool $destroy = true): bool
    {
        $this->doDestroy();
        if (! $destroy && $this->options['break_reconnect']) {
            return $this->reconnect();
        }
        return true;
    }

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
     * @throws Throwable
     */
    public function ping(): bool
    {
        if ($this->options['ping_handler'] instanceof Closure) {
            return (bool) $this->options['ping_handler']($this);
        }

        $pingData = $this->options['ping_data'];
        if ($pingData instanceof Closure) {
            $pingData = $pingData($this);
        }

        if ($this->isAsync() && ! $this->isCo()) {
            // 上一轮探测还没结束时不再叠加新的等待者
            if ($this->pingPending) {
                return true;
            }
            if ($this->send($pingData) === false) {
                return false;
            }
            $pongData = $this->options['pong_data'];
            if ($pongData instanceof Closure) {
                $pongData = $pongData($this);
            }
            $this->lastPongMatched = false;
            $this->pingPending = true;
            $result = $this->recv([
                'timeout' => (float) $this->options['ping_timeout'],
                'success' => function (mixed $data) use ($pongData): void {
                    $this->pingPending = false;
                    $this->lastPongMatched = $data === $pongData;
                    if (! $this->lastPongMatched && $this->isConnected()) {
                        $this->destroy(false);
                    }
                },
            ]);
            if ($result === false) {
                $this->pingPending = false;
                return false;
            }
            return true;
        }

        if ($this->send($pingData) === false) {
            return false;
        }

        $pongData = $this->options['pong_data'];
        if ($pongData instanceof Closure) {
            $pongData = $pongData($this);
        }

        $this->lastPongMatched = false;
        $this->lastPongMatched = $this->recv(['timeout' => $this->options['ping_timeout']]) === $pongData;
        return $this->lastPongMatched;
    }

    public function isLastPongMatched(): bool
    {
        return $this->lastPongMatched;
    }

    /**
     * @param array<string, mixed> $options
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
                'max_package_size' => (int) ($this->options['max_package_size'] ?? 0),
            ]);
        }

        // 透传底层 socket 需要的选项，避免在 TcpClient 与 Socket 之间重复配置
        $socketOptions = array_intersect_key($options, array_flip([
            'ssl', 'context', 'rw_timeout', 'blocking', 'read_buffer_size', 'write_buffer_size',
        ]));
        $shouldAsync = $this->shouldUseAsync();
        if ($this->connectionOpen && ! $wasAsync && $shouldAsync) {
            $this->initAsyncConnection();
        } elseif ($wasAsync && ! $shouldAsync) {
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
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    public function isConnected(): bool
    {
        return $this->socket->isConnected();
    }

    public function dataDequeue(): mixed
    {
        return $this->dataQueue->isEmpty() ? null : $this->dataQueue->dequeue();
    }

    /**
     * 当前异步连接是否发生过协议解析失败.
     */
    public function hasProtocolError(): bool
    {
        return isset($this->asyncConn) && $this->asyncConn->hasProtocolError();
    }

    /**
     * 连接是否空闲：没有残留帧、挂起读取和待发送数据，可安全归还连接池.
     */
    public function isIdle(): bool
    {
        if (! isset($this->asyncConn)) {
            // 协议解析器里可能残留未拼完的半帧，这样的连接不能归还连接池
            return $this->dataQueue->isEmpty()
                && (! isset($this->protocolHandler) || ! $this->protocolHandler->hasPendingBuffer());
        }

        return $this->eventQueue === []
            && ($this->received === null || $this->received->isEmpty())
            && $this->sendQueue->isEmpty()
            && ! $this->asyncConn->hasPendingWrites()
            && ! $this->asyncConn->hasPendingInput();
    }

    /**
     * 将外部已读取的数据喂给协议处理器（例如 WebSocket 握手后剩余的字节）.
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

    public function getSocket(): SocketInterface
    {
        return $this->socket;
    }

    /**
     * 创建底层 socket（子类可覆盖以便注入自定义实现）.
     */
    protected function createSocket(): SocketInterface
    {
        return new Socket();
    }

    /**
     * 等待至少一帧进入接收队列.
     * @return bool false 表示超时或连接已断开
     * @throws Throwable
     */
    protected function waitForFrame(int $length, ?float $deadline): bool
    {
        while ($this->dataQueue->isEmpty()) {
            if (! $this->isConnected()) {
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
            if ($data === false || ($data === '' && ! $this->socket->isConnected())) {
                $this->destroy(false);
                return false;
            }
            if ($data === '') {
                $delay = (float) $this->options['wait_sleep'];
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
     * 用匹配器判断帧是否属于当前读取者.
     */
    protected function isMatched(callable $match, mixed $frame): bool
    {
        try {
            return (bool) $match($frame);
        } catch (Throwable) {
            // 匹配器异常按“不匹配”处理，避免打断读取循环
            return false;
        }
    }

    /**
     * 关闭连接并清理资源，关闭事件只在这里触发一次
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

    protected function startPing(): void
    {
        $timer = Runtime::getTimer();
        if (! $this->options['ping_interval'] || ! $timer) {
            return;
        }
        $this->clearPing();
        $this->options['ping_interval_id'] = $timer->tick($this->options['ping_interval'], function (): void {
            if (! $this->isConnected()) {
                $this->destroy(false);
                return;
            }

            $sequence = $this->connectSequence;
            try {
                $ok = $this->ping();
            } catch (Throwable) {
                $ok = false;
            }
            if (! $ok) {
                // ping 内部可能已经触发过重连，不能再次销毁新建立的连接
                if ($this->connectSequence === $sequence) {
                    $this->destroy(false);
                }
                return;
            }
            if (! $this->socket->isConnected() && $this->connectSequence === $sequence) {
                $this->destroy(false);
            }
        });
    }

    protected function clearPing(): void
    {
        $timer = Runtime::getTimer();
        if (isset($this->options['ping_interval_id']) && $timer) {
            $timer->del($this->options['ping_interval_id']);
            unset($this->options['ping_interval_id']);
        }
        $this->pingPending = false;
        $this->lastPongMatched = false;
    }

    protected function onConnectAfter(): void
    {
    }

    protected function sleep(): void
    {
        $this->sleepFor((float) $this->options['wait_sleep']);
    }

    private function sleepFor(float $seconds): void
    {
        // 没有 Timer 时 Runtime::sleep() 是空操作，会退化成忙等
        if (Runtime::getTimer() === null) {
            if ($seconds > 0) {
                usleep((int) ($seconds * 1000000));
            }
            return;
        }
        Runtime::sleep($seconds);
    }

    /**
     * 只为单次读取设置截止时间，读完后还原，不依赖具体 Socket 实现.
     */
    private function recvWithDeadline(int $length, float $remaining): false|string
    {
        $resource = $this->socket->exportResource();
        if (! is_resource($resource)) {
            return $this->socket->recv($length);
        }

        $configured = (float) ($this->options['rw_timeout'] ?? 0);
        $timeout = $configured > 0 ? $configured : (float) ini_get('default_socket_timeout');
        $limit = $timeout > 0 ? min($remaining, $timeout) : $remaining;
        $microseconds = max(1, (int) ceil($limit * 1000000));
        stream_set_timeout($resource, intdiv($microseconds, 1000000), $microseconds % 1000000);

        try {
            return $this->socket->recv($length);
        } finally {
            // 只还原显式配置过的 rw_timeout；否则会给原本未设置超时的 socket 装上 default_socket_timeout
            if ($configured > 0 && is_resource($resource)) {
                $seconds = (int) $configured;
                stream_set_timeout($resource, $seconds, (int) (($configured - $seconds) * 1000000));
            }
        }
    }
}
