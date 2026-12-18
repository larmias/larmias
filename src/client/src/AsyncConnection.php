<?php

declare(strict_types=1);

namespace Larmias\Client;

use Larmias\Client\Traits\Protocol;
use Larmias\Contracts\Client\AsyncConnectionInterface;
use Larmias\Contracts\Client\SocketInterface;
use Larmias\Contracts\EventLoopInterface;
use Larmias\Stringable\StringBuffer;
use Larmias\Support\Traits\HasEvents;
use RuntimeException;
use Throwable;

use function microtime;

/**
 * @phpstan-consistent-constructor
 */
class AsyncConnection implements AsyncConnectionInterface
{
    use HasEvents;
    use Protocol;

    public const ON_CLOSE = 'close';

    public const ON_EOF = 'eof';

    public const ON_ERROR = 'error';

    /**
     * 关闭前刷写发送缓冲的时间预算（秒），避免对端消费慢时长时间占用事件循环.
     * @var float
     */
    private const FLUSH_BUDGET = 0.1;

    /**
     * @var array<string, mixed>
     */
    protected array $options = [
        'max_read_size' => 65535,
        'protocol' => null,
        'max_package_size' => 0,
    ];

    /**
     * 发送数据缓冲区.
     */
    protected StringBuffer $sendBuffer;

    protected SocketInterface $socket;

    protected bool $closed = false;

    /**
     * @var bool 写入已出现不可恢复错误，关闭时不再尝试刷写
     */
    protected bool $writeFailed = false;

    /**
     * @var bool 协议解析失败（区别于普通写入或网络错误）
     */
    protected bool $protocolFailed = false;

    public function __construct(
        protected EventLoopInterface $eventLoop,
        ?SocketInterface $socket = null,
        protected bool $isRead = true,
    ) {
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
                try {
                    $this->fireEvent(self::ON_DATA, $data);
                } catch (Throwable $e) {
                    // 回调抛错不是协议解析失败，不能因此断开连接
                    $this->fireEvent(self::ON_ERROR, $e);
                }
            });
        } catch (Throwable $e) {
            // 协议解析失败说明字节流已失步，只能断开连接；异常不能逃进事件循环
            $this->protocolFailed = true;
            $this->fireEvent(self::ON_ERROR, $e);
            $this->close();
        }
    }

    /**
     * 协议解析是否失败.
     */
    public function hasProtocolError(): bool
    {
        return $this->protocolFailed;
    }

    public function onWrite(): void
    {
        if (! $this->isConnected()) {
            $this->close();
            return;
        }

        $buffer = $this->sendBuffer->toString();
        $dataLen = strlen($buffer);
        try {
            $len = $this->socket->send($buffer);
        } catch (Throwable $e) {
            $this->fail(new RuntimeException('Failed to write to async connection: ' . $e->getMessage(), 0, $e));
            return;
        }

        if ($len === false) {
            $this->fail(new RuntimeException('Failed to write to async connection'));
            return;
        }

        if ($len === $dataLen) {
            $this->eventLoop->offWritable($this->socket->exportResource());
            $this->sendBuffer->flush();
            $this->fireEvent(self::ON_BUFFER_DRAIN);
            return;
        }

        if ($len > 0) {
            $this->sendBuffer->take($len);
            return;
        }

        // 非阻塞 socket 上 0 表示 EAGAIN/暂时不可写，保留监听等待下次可写
    }

    public function hasPendingWrites(): bool
    {
        return ! $this->sendBuffer->isEmpty();
    }

    /**
     * 协议缓冲区里是否还有未组成完整包的字节
     */
    public function hasPendingInput(): bool
    {
        return $this->protocolHandler->hasPendingBuffer();
    }

    /**
     * @param array<string, mixed> $options
     */
    public function send(mixed $data, array $options = []): false|int
    {
        if (! $this->isConnected()) {
            $this->close();
            return false;
        }

        $rawData = $options['rawData'] ?? false;
        if (! $rawData && $this->protocol) {
            $data = $this->protocol->pack($data);
            if ($data === '') {
                return false;
            }
        }

        $data = (string) $data;
        if ($this->sendBuffer->isEmpty()) {
            $dataLen = strlen($data);
            try {
                $len = $this->socket->send($data);
            } catch (Throwable $e) {
                throw new RuntimeException('Failed to write to async connection: ' . $e->getMessage(), 0, $e);
            }
            if ($len === false) {
                throw new RuntimeException('Failed to write to async connection');
            }
            if ($len === $dataLen) {
                return $len;
            }
            if ($len > 0) {
                $this->sendBuffer->write(substr($data, $len));
            } else {
                $this->sendBuffer->write($data);
            }
            $this->eventLoop->onWritable($this->socket->exportResource(), [$this, 'onWrite']);

            return $len > 0 ? $len : false;
        }

        $this->sendBuffer->append($data);

        return false;
    }

    public function connect(string $host, int $port, float $timeout = 0): bool
    {
        $connected = $this->socket->isConnected();

        if (! $connected) {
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
            $this->writeFailed = false;
            $this->protocolFailed = false;
        }

        if ($connected && $this->isRead) {
            $this->eventLoop->onReadable($this->socket->exportResource(), [$this, 'onRead']);
        }

        return $connected;
    }

    public function isConnected(): bool
    {
        return ! $this->closed && $this->socket->isConnected();
    }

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
        if (! is_resource($resource)) {
            return false;
        }

        $this->eventLoop->offReadable($resource);
        $this->eventLoop->offWritable($resource);
        return true;
    }

    /**
     * @param array<string, mixed> $options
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

    public function getSocket(): SocketInterface
    {
        return $this->socket;
    }

    public function getFd(): int
    {
        return $this->socket->getFd();
    }

    /**
     * 关闭前把已缓冲的数据尽量写出去，避免排队中的帧被静默丢弃.
     *
     * socket 是非阻塞的，对端消费慢时这里会长时间占用事件循环，因此只给有限的刷写预算。
     */
    protected function flushSendBuffer(): void
    {
        if ($this->writeFailed) {
            return;
        }
        $deadline = microtime(true) + self::FLUSH_BUDGET;
        while (! $this->sendBuffer->isEmpty()) {
            try {
                $length = $this->socket->send($this->sendBuffer->toString());
            } catch (Throwable) {
                return;
            }
            if ($length === false || $length <= 0) {
                return;
            }
            $this->sendBuffer->take($length);
            if (microtime(true) >= $deadline) {
                return;
            }
        }
    }

    /**
     * 不可恢复的写入错误：通知一次错误事件后关闭连接.
     */
    protected function fail(Throwable $e): void
    {
        if ($this->closed) {
            return;
        }
        $this->writeFailed = true;
        $this->fireEvent(self::ON_ERROR, $e);
        $this->close();
    }
}
