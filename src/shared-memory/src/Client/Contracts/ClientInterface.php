<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Client\Contracts;

/**
 * @method bool auth(string $password)
 * @method bool select(string $name)
 * @method bool ping()
 * @method \Larmias\SharedMemory\Message\Result|null command(string $name, array $args = [])
 * @method bool sendCommand(string $name, array $args = [])
 * @method \Larmias\SharedMemory\Message\Result|null read()
 * @method bool connect()
 * @method int|false send(string $data)
 * @method mixed recv(int $length = 65535)
 * @method mixed sendAndRecv(string $data, array $options = [])
 * @method bool close()
 * @method bool destroy(bool $destroy = true)
 * @method bool reconnect()
 * @method self setOptions(array $options = [])
 * @method array getOptions()
 * @method bool isConnected()
 * @method mixed dataDequeue()
 * @method \Larmias\Contracts\Client\SocketInterface getSocket()
 * @method self on(array|string $name, callable $callback)
 * @method bool hasListen(string $name)
 * @method mixed fireEvent(string $name, ...$args)
 * @method void initProtocolHandler(array $options = [])
 * @method mixed get(string $key, mixed $default = null)
 * @method bool set(string $key, string $value)
 * @method bool del(string $key)
 * @method bool exists(string $key)
 * @method int|false incr(string $key, int $step = 1)
 * @method int|false decr(string $key, int $step = 1)
 * @method bool clear()
 * @method int|null count()
 * @method bool enqueue(string $key, string $value)
 * @method string|null dequeue(string $key)
 * @method bool qeIsEmpty(string $key)
 * @method int qeCount(string $key)
 * @method bool publish(array|string $channels, string $message)
 */
interface ClientInterface
{
}