<?php

declare(strict_types=1);

namespace Larmias\SharedMemory;

use Larmias\SharedMemory\Message\Result;

/**
 * @method bool auth(string $password)
 * @method bool select(string $name)
 * @method bool ping()
 * @method Result|null command(string $name, array $args = [])
 * @method bool sendCommand(string $name, array $args = [], ?string $id = null)
 * @method Result|null read()
 * @method bool connect()
 * @method bool isConnected()
 * @method bool close()
 * @method mixed get(string $key, mixed $default = null)
 * @method bool set(string $key, string $value)
 * @method bool setex(string $key, string $value, int $ttl)
 * @method bool expire(string $key, int $ttl)
 * @method bool del(string $key)
 * @method bool exists(string $key)
 * @method int|false incr(string $key, int $step = 1)
 * @method int|false decr(string $key, int $step = 1)
 * @method int|null ttl(string $key)
 * @method bool clear()
 * @method int|null count()
 * @method bool enqueue(string $key, string $value)
 * @method string|null dequeue(string $key)
 * @method bool qeIsEmpty(string $key)
 * @method int qeCount(string $key)
 * @method bool qeExpire(string $key, int $ttl)
 * @method int|null qeTtl(string $key)
 * @method bool ack(string $token)
 * @method bool nack(string $token)
 * @method array failed(string $key)
 * @method bool clearFailed(string $key)
 * @method bool publish(string|array $channels, string $message)
 * @method bool channelExpire(string $channel, int $ttl)
 * @method int|null channelTtl(string $channel)
 */
class ClientIDE
{
}