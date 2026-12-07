<?php

declare(strict_types=1);

namespace Larmias\Contracts\Client;

interface AsyncConnectionInterface
{
    /**
     * @var string
     */
    public const ON_DATA = 'data';

    /**
     * @var string
     */
    public const ON_BUFFER_DRAIN = 'bufferDrain';

    /**
     * 连接
     * @param string $host
     * @param int $port
     * @param float $timeout
     * @return bool
     */
    public function connect(string $host, int $port, float $timeout = 0): bool;

    /**
     * 配置
     * @param array $options
     * @return AsyncConnectionInterface
     */
    public function setOptions(array $options = []): AsyncConnectionInterface;

    /**
     * 发送数据.
     * @param mixed $data
     * @param array $options
     * @return int|false
     */
    public function send(mixed $data, array $options = []): int|false;

    /**
     * 监听事件
     * @param string|array $name
     * @param callable $callback
     * @return AsyncConnectionInterface
     */
    public function on(string|array $name, callable $callback): AsyncConnectionInterface;

    /*
     * 关闭事件循环监听
     */
    public function off(): bool;

    /**
     * 关闭连接.
     * @return bool
     */
    public function close(): bool;

    /**
     * 是否已连接
     * @return bool
     */
    public function isConnected(): bool;

    /**
     * 获取socket
     * @return mixed
     */
    public function getSocket(): SocketInterface;

    /**
     * 获取文件句柄id
     * @return int
     */
    public function getFd(): int;
}