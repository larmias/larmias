<?php

declare(strict_types=1);

namespace Larmias\Client;

use Larmias\Contracts\Client\ClientException;
use Larmias\Contracts\Client\SocketInterface;

class Socket implements SocketInterface
{
    /**
     * @var resource
     */
    protected mixed $socket = null;

    /**
     * @var bool
     */
    protected bool $connected = false;

    /**
     * @var array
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
     * @param array $options
     */
    public function __construct(array $options = [])
    {
        $this->setOptions($options);
    }

    /**
     * @param string $host
     * @param int $port
     * @param float $timeout
     * @return bool
     */
    public function connect(string $host, int $port, float $timeout = 0): bool
    {
        if (!$this->isConnected()) {
            $this->socket = $this->createSocket($host, $port, $timeout);
            $this->connected = true;
        }

        return $this->connected;
    }

    /**
     * @param array $options
     * @return SocketInterface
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

    /**
     * @param mixed $data
     * @return int|false
     */
    public function send(mixed $data): int|false
    {
        if (!isset($this->socket) || !is_resource($this->socket)) {
            return false;
        }
        return fwrite($this->socket, $data);
    }

    /**
     * @param int $length
     * @return string|false
     */
    public function recv(int $length = 65535): string|false
    {
        if (!isset($this->socket) || !is_resource($this->socket)) {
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

    /** Limit one blocking read without changing the configured timeout for later I/O. */
    public function recvWithTimeout(int $length, float $remaining): string|false
    {
        if (!is_resource($this->socket)) {
            return $this->recv($length);
        }
        $timeout = (float)$this->options['rw_timeout'];
        if ($timeout <= 0) {
            $timeout = (float)ini_get('default_socket_timeout');
        }
        $limit = $timeout > 0 ? min($remaining, $timeout) : $remaining;
        $microseconds = max(1, (int)ceil($limit * 1000000));
        stream_set_timeout($this->socket, intdiv($microseconds, 1000000), $microseconds % 1000000);
        try {
            return $this->recv($length);
        } finally {
            if (is_resource($this->socket)) {
                $seconds = (int)$timeout;
                stream_set_timeout($this->socket, $seconds, (int)(($timeout - $seconds) * 1000000));
            }
        }
    }

    /**
     * 上一次读取是否因超时返回
     * @return bool
     */
    protected function isTimeout(): bool
    {
        if (!isset($this->socket) || !is_resource($this->socket)) {
            return false;
        }

        $meta = stream_get_meta_data($this->socket);
        return !empty($meta['timed_out']);
    }

    /**
     * @return bool
     */
    public function close(): bool
    {
        if (!$this->connected) {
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

    /**
     * @return bool
     */
    public function isConnected(): bool
    {
        return $this->connected && is_resource($this->socket) && !feof($this->socket);
    }

    /**
     * @return resource
     */
    public function exportResource(): mixed
    {
        return $this->socket;
    }

    /**
     * 创建socket
     * @param string $host
     * @param int $port
     * @param float $timeout
     * @return resource
     */
    protected function createSocket(string $host, int $port, float $timeout = 0): mixed
    {
        $socket = function () use ($host, $port, $timeout) {
            set_error_handler(fn() => null);
            $context = null;
            if (!empty($this->options['context'])) {
                $context = stream_context_create($this->options['context']);
            }
            $scheme = $this->options['ssl'] ? 'ssl://' : 'tcp://';
            $conn = stream_socket_client(
                $scheme . $host . ':' . $port, $errCode, $errMsg,
                $timeout, STREAM_CLIENT_CONNECT, $context
            );
            restore_error_handler();
            if (!is_resource($conn)) {
                throw new ClientException($errMsg, $errCode);
            }
            return $conn;
        };

        $beginTime = microtime(true);

        while (true) {
            try {
                return $this->setSocketOptions($socket(), $this->options);
            } catch (ClientException $e) {
                // $timeout 是 float，`0.0 === 0` 为 false，必须用大小比较判断"不重试"
                if ($timeout <= 0 || microtime(true) - $beginTime >= $timeout) {
                    throw $e;
                }
                usleep(100000);
            }
        }
    }

    protected function setSocketOptions(mixed $socket, array $options): mixed
    {
        // rw_timeout <= 0 表示不设置读取超时；stream_set_timeout(0) 会导致 fread 立即返回 false
        if (isset($options['rw_timeout']) && (float)$options['rw_timeout'] > 0) {
            $seconds = (int)$options['rw_timeout'];
            $microseconds = (int)round(((float)$options['rw_timeout'] - $seconds) * 1000000);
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

    /**
     * @return int
     */
    public function getFd(): int
    {
        return isset($this->socket) && is_resource($this->socket) ? (int)$this->socket : 0;
    }
}