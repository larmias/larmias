<?php

declare(strict_types=1);

namespace Larmias\Client;

use Larmias\Client\Traits\Protocol;
use Larmias\Contracts\Client\AsyncConnectionInterface;
use Larmias\Contracts\Client\SocketInterface;
use Larmias\Contracts\EventLoopInterface;
use Larmias\Support\Traits\HasEvents;
use Larmias\Stringable\StringBuffer;
use Throwable;
use function microtime;

class AsyncConnection implements AsyncConnectionInterface
{
    use HasEvents, Protocol;

    public const ON_CLOSE = 'close';

    public const ON_EOF = 'eof';

    public const ON_ERROR = 'error';

    /**
     * 关闭前刷写发送缓冲的时间预算（秒），避免对端消费慢时长时间占用事件循环
     * @var float
     */
    private const FLUSH_BUDGET = 0.1;

    /**
     * @var array
     */
    protected array $options = [
        'max_read_size' => 65535,
        'protocol' => null,
        'max_package_size' => 0,
    ];

    /**
     * 发送数据缓冲区
     * @var StringBuffer
     */
    protected StringBuffer $sendBuffer;

    /**
     * @var SocketInterface
     */
    protected SocketInterface $socket;

    /**
     * @var bool
     */
    protected bool $closed = false;

    /**
     * 连续写入失败次数，避免不可写时永久占用事件循环
     * @var int
     */
    protected int $writeFailures = 0;

    public function __construct(
        protected EventLoopInterface $eventLoop,
        ?SocketInterface             $socket = null,
        protected bool               $isRead = true,
    )
    {
        $this->sendBuffer = new StringBuffer();
        $this->socket = $socket ?: new Socket();
        $this->initProtocolHandler();
        if ($this->isRead && $this->socket->isConnected()) {
            $this->eventLoop->onReadable($this->socket->exportResource(), [$this, 'onRead']);
        }
    }

    public static function make(EventLoopInterface $eventLoop, ?SocketInterface $socket = null, bool $isRead = true): static
    {
        return new static($eventLoop, $socket, $isRead);
    }

    /**
     * @return void
     * @throws Throwable
     */
    public function onRead(): void
    {
        $buffer = $this->socket->recv($this->options['max_read_size']);
        if ($buffer === false) {
            $this->close();
            return;
        }
        if ($buffer === '') {
            $resource = $this->socket->exportResource();
            if (is_resource($resource) && feof($resource)) {
                $this->fireEvent(self::ON_EOF);
                $this->close();
            }
            return;
        }

        $this->pushData($buffer);
    }

    public function pushData(string $buffer): void
    {
        try {
            $this->protocolHandler->handle($buffer, function (mixed $data) {
                $this->fireEvent(self::ON_DATA, $data);
            });
        } catch (Throwable $e) {
            // 协议解析失败说明字节流已失步，只能断开连接；异常不能逃进事件循环
            $this->fireEvent(self::ON_ERROR, $e);
            $this->close();
        }
    }

    /**
     * @return void
     */
    public function onWrite(): void
    {
        if (!$this->isConnected()) {
            $this->close();
            return;
        }

        $buffer = $this->sendBuffer->toString();
        $dataLen = strlen($buffer);
        $len = $this->socket->send($buffer);
        if ($len === $dataLen) {
            $this->eventLoop->offWritable($this->socket->exportResource());
            $this->sendBuffer->flush();
            $this->writeFailures = 0;
            $this->fireEvent(self::ON_BUFFER_DRAIN);
            return;
        }

        if ($len > 0) {
            $this->sendBuffer->take($len);
            $this->writeFailures = 0;
            return;
        }

        // 非阻塞 socket 上 0/false 通常是 EAGAIN，允许重试；连续失败则断开
        if (++$this->writeFailures >= 3) {
            $this->close();
        }
    }

    public function hasPendingWrites(): bool
    {
        return !$this->sendBuffer->isEmpty();
    }

    /**
     * 协议缓冲区里是否还有未组成完整包的字节
     */
    public function hasPendingInput(): bool
    {
        return $this->protocolHandler->hasPendingBuffer();
    }

    /**
     * @param mixed $data
     * @param array $options
     * @return int|false
     */
    public function send(mixed $data, array $options = []): int|false
    {
        if (!$this->isConnected()) {
            $this->close();
            return false;
        }

        $rawData = $options['rawData'] ?? false;
        if (!$rawData && $this->protocol) {
            $data = $this->protocol->pack($data);
            if ($data === '') {
                return false;
            }
        }

        if ($this->sendBuffer->isEmpty()) {
            $dataLen = strlen($data);
            $len = $this->socket->send($data);
            if ($len === $dataLen) {
                return $len;
            }
            if ($len > 0) {
                $this->sendBuffer->write(substr($data, $len));
            } else {
                if (!$this->isConnected()) {
                    $this->close();
                    return false;
                }
                $this->sendBuffer->write($data);
            }
            $this->eventLoop->onWritable($this->socket->exportResource(), [$this, 'onWrite']);

            return $len > 0 ? $len : false;
        }

        $this->sendBuffer->append($data);

        return false;
    }

    /**
     * @param string $host
     * @param int $port
     * @param float $timeout
     * @return bool
     */
    public function connect(string $host, int $port, float $timeout = 0): bool
    {
        $connected = $this->socket->isConnected();

        if (!$connected) {
            // 先以阻塞方式完成握手，再切回非阻塞，避免连接尚未建立就注册可读事件
            $this->socket->setOptions([
                'blocking' => true,
                'rw_timeout' => $timeout,
            ]);
            $connected = $this->socket->connect($host, $port, $timeout);
            $this->socket->setOptions([
                'blocking' => false,
                'read_buffer_size' => 0,
            ]);
            $this->closed = false;
        }

        if ($connected && $this->isRead) {
            $this->eventLoop->onReadable($this->socket->exportResource(), [$this, 'onRead']);
        }

        return $connected;
    }

    /**
     * @return bool
     */
    public function isConnected(): bool
    {
        return !$this->closed && $this->socket->isConnected();
    }

    /**
     * @return bool
     */
    public function close(): bool
    {
        if ($this->closed) {
            return true;
        }
        $this->flushSendBuffer();
        $this->closed = true;
        $this->off();
        $result = $this->socket->close();
        $this->fireEvent(self::ON_CLOSE, $this);
        return $result;
    }

    public function off(): bool
    {
        $resource = $this->socket->exportResource();
        if (!is_resource($resource)) {
            return false;
        }

        $this->eventLoop->offReadable($resource);
        $this->eventLoop->offWritable($resource);
        return true;
    }

    /**
     * @param array $options
     * @return AsyncConnectionInterface
     */
    public function setOptions(array $options = []): AsyncConnectionInterface
    {
        $this->options = array_merge($this->options, $options);
        $socketOptions = array_intersect_key(
            $this->options,
            array_flip(['rw_timeout', 'blocking', 'read_buffer_size', 'write_buffer_size', 'context'])
        );
        $this->socket->setOptions($socketOptions);
        $this->initProtocolHandler($this->options);
        return $this;
    }

    /**
     * @return SocketInterface
     */
    public function getSocket(): SocketInterface
    {
        return $this->socket;
    }

    /**
     * @return int
     */
    public function getFd(): int
    {
        return $this->socket->getFd();
    }

    /**
     * 关闭前把已缓冲的数据尽量写出去，避免排队中的帧被静默丢弃
     *
     * socket 是非阻塞的，对端消费慢时这里会长时间占用事件循环，因此只给有限的刷写预算。
     * @return void
     */
    protected function flushSendBuffer(): void
    {
        $deadline = microtime(true) + self::FLUSH_BUDGET;
        while (!$this->sendBuffer->isEmpty()) {
            $length = $this->socket->send($this->sendBuffer->toString());
            if ($length === false || $length <= 0) {
                return;
            }
            $this->sendBuffer->take($length);
            if (microtime(true) >= $deadline) {
                return;
            }
        }
    }
}
