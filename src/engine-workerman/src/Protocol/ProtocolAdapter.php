<?php

declare(strict_types=1);

namespace Larmias\Engine\WorkerMan\Protocol;

use Larmias\Contracts\ProtocolInterface;
use RuntimeException;
use function class_exists;
use function is_object;
use function is_string;
use function spl_object_id;

/**
 * 将 Larmias 的实例协议适配为 WorkerMan 需要的静态协议类。
 */
class ProtocolAdapter
{
    /**
     * 默认协议（未绑定 worker 时使用）
     * @var ProtocolInterface|null
     */
    protected static ?ProtocolInterface $protocol = null;

    /**
     * @var ProtocolInterface[]
     */
    protected static array $instances = [];

    /**
     * worker 对象 id => 协议类或实例
     * @var array<int, ProtocolInterface|string>
     */
    protected static array $workerProtocols = [];

    /**
     * @param ProtocolInterface|string $protocol
     * @return void
     */
    public static function setProtocol(ProtocolInterface|string $protocol): void
    {
        static::$protocol = is_string($protocol) ? new $protocol() : $protocol;
    }

    /**
     * @param object $worker
     * @param ProtocolInterface|string $protocol
     * @return void
     */
    public static function bindWorker(object $worker, ProtocolInterface|string $protocol): void
    {
        static::$workerProtocols[spl_object_id($worker)] = $protocol;
    }

    /**
     * 在子进程启动时把当前 worker 的协议设为默认协议。
     * UDP 连接没有 worker 属性，无法按连接解析，需要在每个 worker 进程内切换默认协议。
     * @param object $worker
     * @return void
     */
    public static function activateWorker(object $worker): void
    {
        $protocol = static::$workerProtocols[spl_object_id($worker)] ?? null;

        if ($protocol instanceof ProtocolInterface) {
            static::$protocol = $protocol;
            return;
        }

        if (is_string($protocol) && class_exists($protocol)) {
            static::$protocol = static::$instances[$protocol] ??= new $protocol();
        }
    }

    /**
     * @return ProtocolInterface|null
     */
    public static function getDefaultProtocol(): ?ProtocolInterface
    {
        return static::$protocol;
    }

    /**
     * @param string $buffer
     * @param mixed $connection
     * @return int
     */
    public static function input(string $buffer, mixed $connection = null): int
    {
        return static::resolve($connection)->input($buffer);
    }

    /**
     * @param string $buffer
     * @param mixed $connection
     * @return mixed
     */
    public static function decode(string $buffer, mixed $connection = null): mixed
    {
        return static::resolve($connection)->unpack($buffer);
    }

    /**
     * @param mixed $data
     * @param mixed $connection
     * @return string
     */
    public static function encode(mixed $data, mixed $connection = null): string
    {
        return static::resolve($connection)->pack($data);
    }

    /**
     * @param mixed $connection
     * @return ProtocolInterface
     */
    protected static function resolve(mixed $connection): ProtocolInterface
    {
        $protocol = null;
        if (is_object($connection) && isset($connection->worker) && is_object($connection->worker)) {
            $protocol = static::$workerProtocols[spl_object_id($connection->worker)] ?? null;
        }

        if ($protocol instanceof ProtocolInterface) {
            return $protocol;
        }

        if (is_string($protocol) && class_exists($protocol)) {
            return static::$instances[$protocol] ??= new $protocol();
        }

        if (static::$protocol === null) {
            throw new RuntimeException('WorkerMan protocol adapter is not initialized');
        }

        return static::$protocol;
    }
}
