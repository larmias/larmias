<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer\Contracts;

interface EventInterface
{
    /**
     * @var string
     */
    public const ON_CONNECT = 'connect';

    /**
     * @var string
     */
    public const ON_DISCONNECT = 'disconnect';

    /**
     * 监听事件
     * @param string $name
     * @param mixed $handler
     * @param string $nsp
     * @return EventInterface
     */
    public function on(string $name, mixed $handler, string $nsp = '/'): EventInterface;

    /**
     * 获取全部命名空间
     * @return array
     */
    public function namespaces(): array;

    /**
     * 是否监听事件
     * @param string $name
     * @param string $nsp
     * @return boolean
     */
    public function hasListen(string $name, string $nsp = '/'): bool;

    /**
     * 事件触发
     * @param string $name
     * @param string $nsp
     * @param mixed ...$args
     * @return mixed
     */
    public function trigger(string $name, string $nsp = '/', ...$args): mixed;
}