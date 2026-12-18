<?php

declare(strict_types=1);

namespace Larmias\Client;

use InvalidArgumentException;
use Larmias\Contracts\Client\ClientException;
use Larmias\Contracts\Client\SocketInterface;

use function in_array;
use function is_array;
use function str_contains;

class Socket implements SocketInterface
{
    /**
     * 这些错误说明目标明确不可达，重试同一目标不会成功
     * @var int[]
     */
    private const NON_RETRYABLE_ERRNO = [
        111,   // ECONNREFUSED (Linux/macOS)
        101,   // ENETUNREACH (Linux/macOS)
        113,   // EHOSTUNREACH (Linux/macOS)
        10061, // WSAECONNREFUSED (Windows)
        10051, // WSAENETUNREACH (Windows)
        10065, // WSAEHOSTUNREACH (Windows)
    ];

    /**
     * @var null|resource
     */
    protected mixed $socket = null;

    protected bool $connected = false;

    /**
     * @var array<string, mixed>
     */
    protected array $options = [
        'rw_timeout' => 0,
        'blocking' => true,
        'read_buffer_size' => null,
        'write_buffer_size' => null,
        'context' => [],
        'ssl' => false,
    ];

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(array $options = [])
    {
        $this->setOptions($options);
    }

    public function connect(string $host, int $port, float $timeout = 0): bool
    {
        if (! $this->isConnected()) {
            $this->socket = $this->createSocket($host, $port, $timeout);
            $this->connected = true;
        }

        return $this->connected;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function setOptions(array $options = []): SocketInterface
    {
        $this->options = array_merge($this->options, $options);
        // 连接已关闭时 $this->socket 仍是失效句柄，直接作用于它会触发 TypeError
        if (isset($this->socket) && is_resource($this->socket)) {
            $this->setSocketOptions($this->socket, $options);
        }
        return $this;
    }

    public function send(mixed $data): false|int
    {
        if (! isset($this->socket) || ! is_resource($this->socket)) {
            return false;
        }
        return fwrite($this->socket, $data);
    }

    public function recv(int $length = 65535): false|string
    {
        if (! isset($this->socket) || ! is_resource($this->socket)) {
            return false;
        }

        $data = fread($this->socket, $length);
        // 读超时在不同平台/PHP 版本下可能返回 false，统一成空串表示"暂时没有数据"，
        // 避免上层把超时误判成连接异常而断开
        if ($data === false && $this->isTimeout()) {
            return '';
        }

        return $data;
    }

    public function close(): bool
    {
        if (! $this->connected) {
            return true;
        }

        if (isset($this->socket) && is_resource($this->socket)) {
            fclose($this->socket);
        }

        // 释放失效句柄，避免后续 setOptions/exportResource 作用在已关闭的资源上
        $this->socket = null;
        $this->connected = false;

        return true;
    }

    public function isConnected(): bool
    {
        return $this->connected && is_resource($this->socket) && ! feof($this->socket);
    }

    /**
     * @return resource
     */
    public function exportResource(): mixed
    {
        return $this->socket;
    }

    public function getFd(): int
    {
        return isset($this->socket) && is_resource($this->socket) ? (int) $this->socket : 0;
    }

    /**
     * 上一次读取是否因超时返回.
     */
    protected function isTimeout(): bool
    {
        if (! isset($this->socket) || ! is_resource($this->socket)) {
            return false;
        }

        $meta = stream_get_meta_data($this->socket);
        return ! empty($meta['timed_out']);
    }

    /**
     * 创建socket.
     * @return resource
     */
    protected function createSocket(string $host, int $port, float $timeout = 0): mixed
    {
        $contextOptions = $this->options['context'] ?? [];
        if (! is_array($contextOptions)) {
            throw new InvalidArgumentException('Socket context option must be an array');
        }

        $socket = function (float $attemptTimeout) use ($host, $port, $contextOptions) {
            $errCode = 0;
            $errMsg = '';
            $conn = false;
            set_error_handler(static fn (): bool => false);
            try {
                $context = null;
                if (! empty($contextOptions)) {
                    $context = stream_context_create($contextOptions);
                }
                $scheme = $this->options['ssl'] ? 'ssl://' : 'tcp://';
                $conn = stream_socket_client(
                    $scheme . $host . ':' . $port,
                    $errCode,
                    $errMsg,
                    $attemptTimeout,
                    STREAM_CLIENT_CONNECT,
                    $context
                );
            } finally {
                restore_error_handler();
            }
            if (! is_resource($conn)) {
                throw new ClientException($errMsg !== '' ? $errMsg : 'Failed to connect to ' . $host . ':' . $port, $errCode);
            }
            return $conn;
        };

        $beginTime = microtime(true);
        $lastError = null;

        while (true) {
            // 单次尝试只能用剩余预算，否则多次重试会让总耗时成倍超出 $timeout
            $remaining = $timeout > 0 ? $timeout - (microtime(true) - $beginTime) : $timeout;
            if ($timeout > 0 && $remaining <= 0) {
                throw $lastError ?? new ClientException('Connection timed out');
            }

            try {
                return $this->setSocketOptions($socket($remaining), $this->options);
            } catch (ClientException $e) {
                $lastError = $e;
                // 被拒绝、不可达或域名解析失败时重试不会成功，直接抛出，避免白等满 $timeout
                if ($timeout <= 0 || ! $this->isRetryableConnectError($e)) {
                    throw $e;
                }
                $remaining = $timeout - (microtime(true) - $beginTime);
                if ($remaining <= 0) {
                    throw $e;
                }
                usleep((int) min(100000, $remaining * 1000000));
            }
        }
    }

    /**
     * 连接失败是否值得重试.
     */
    protected function isRetryableConnectError(ClientException $e): bool
    {
        // ClientException 把 errno 存在 errCode 上，getCode() 恒为 0
        $code = $e->getErrCode();
        if (in_array($code, self::NON_RETRYABLE_ERRNO, true)) {
            return false;
        }

        // errCode 为 0 通常是 DNS 解析失败，重试同样不会成功
        return ! ($code === 0 && str_contains($e->getMessage(), 'getaddrinfo'));
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function setSocketOptions(mixed $socket, array $options): mixed
    {
        // rw_timeout <= 0 表示不设置读取超时；stream_set_timeout(0) 会导致 fread 立即返回 false
        if (isset($options['rw_timeout']) && (float) $options['rw_timeout'] > 0) {
            $seconds = (int) $options['rw_timeout'];
            $microseconds = (int) round(((float) $options['rw_timeout'] - $seconds) * 1000000);
            stream_set_timeout($socket, $seconds, $microseconds);
        }

        if (isset($options['blocking'])) {
            stream_set_blocking($socket, $options['blocking']);
        }

        if (isset($options['read_buffer_size'])) {
            stream_set_read_buffer($socket, $options['read_buffer_size']);
        }

        if (isset($options['write_buffer_size'])) {
            stream_set_write_buffer($socket, $options['write_buffer_size']);
        }

        return $socket;
    }
}
