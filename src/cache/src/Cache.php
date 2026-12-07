<?php

declare(strict_types=1);

namespace Larmias\Cache;

use Larmias\Cache\Contracts\CacheDriverInterface;
use Larmias\Cache\Events\CacheClear;
use Larmias\Cache\Events\CacheDelete;
use Larmias\Cache\Events\CacheHas;
use Larmias\Cache\Events\CacheMultipleDelete;
use Larmias\Cache\Events\CacheMultipleRead;
use Larmias\Cache\Events\CacheMultipleWrite;
use Larmias\Cache\Events\CacheRead;
use Larmias\Cache\Events\CacheWrite;
use Larmias\Contracts\Cache\CacheTagHandlerInterface;
use Larmias\Contracts\Cache\CacheTagInterface;
use Larmias\Contracts\CacheInterface;
use Larmias\Support\Traits\InteractsWithTime;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\SimpleCache\InvalidArgumentException;
use Throwable;
use function Larmias\Support\value;

class Cache implements CacheInterface, CacheTagInterface
{
    use InteractsWithTime;

    /**
     * @param CacheDriverInterface $driver
     * @param string $driverName
     * @param EventDispatcherInterface|null $eventDispatcher
     */
    public function __construct(
        protected CacheDriverInterface      $driver,
        protected string                    $driverName = 'default',
        protected ?EventDispatcherInterface $eventDispatcher = null,
    )
    {
    }

    public function tag(string|array $tags): CacheTagHandlerInterface
    {
        return new CacheTagHandler((array)$tags, $this, $this->driver);
    }

    /**
     * @param string $key
     * @param mixed $default
     * @return mixed
     * @throws InvalidArgumentException
     */
    public function get($key, $default = null): mixed
    {
        $value = $this->driver->get($key);
        $isNullValue = is_null($value);
        $this->event(new CacheRead($this->driverName, $key, $value, !$isNullValue));
        if ($isNullValue) {
            $value = value($default);
        }
        return $value;
    }

    /**
     * @param string $key
     * @param mixed $value
     * @param int|\DateTimeInterface|\DateInterval $ttl
     * @return bool
     * @throws InvalidArgumentException
     */
    public function set($key, $value, $ttl = null): bool
    {
        if (is_null($ttl)) {
            $ttl = $this->driver->getConfig('expire', 0);
        }

        $ttl = $this->secondsUntil($ttl);
        $result = $this->driver->set($key, $value, $ttl);
        $this->event(new CacheWrite($this->driverName, $key, $value, $ttl, $result));
        return $result;
    }

    /**
     * @param string $key
     * @return bool
     * @throws InvalidArgumentException
     */
    public function delete($key): bool
    {
        $result = $this->driver->delete($key);
        $this->event(new CacheDelete($this->driverName, $key, $result));
        return $result;
    }

    /**
     * @return bool
     */
    public function clear(): bool
    {
        $result = $this->driver->clear();
        $this->event(new CacheClear($this->driverName, $result));
        return $result;
    }

    /**
     * @param array $keys
     * @param mixed $default
     * @return iterable
     * @throws InvalidArgumentException
     */
    public function getMultiple($keys, $default = null): iterable
    {
        $result = $this->driver->getMultiple($keys);
        $values = [];
        $valuesOfSuccess = [];
        foreach ($result as $key => $value) {
            $valuesOfSuccess[$key] = !is_null($value);
            $values[$key] = $valuesOfSuccess[$key] ? $value : value($default);
        }

        $this->event(new CacheMultipleRead($this->driverName, $keys, $values, $valuesOfSuccess));

        return $values;
    }

    /**
     * @param array $values
     * @param int|\DateTimeInterface|\DateInterval $ttl
     * @return bool
     * @throws InvalidArgumentException
     */
    public function setMultiple($values, $ttl = null): bool
    {
        if (is_null($ttl)) {
            $ttl = $this->driver->getConfig('expire', 0);
        }

        $ttl = $this->secondsUntil($ttl);
        $result = $this->driver->setMultiple($values, $ttl);
        $this->event(new CacheMultipleWrite($this->driverName, $values, $ttl, $result));
        return $result;
    }

    /**
     * @param array $keys
     * @return bool
     * @throws InvalidArgumentException
     */
    public function deleteMultiple($keys): bool
    {
        $result = $this->driver->deleteMultiple($keys);
        $this->event(new CacheMultipleDelete($this->driverName, $keys, $result));
        return $result;
    }

    /**
     * @param string $key
     * @return bool
     * @throws InvalidArgumentException
     */
    public function has($key): bool
    {
        $result = $this->driver->has($key);
        $this->event(new CacheHas($this->driverName, $key, $result));
        return $result;
    }

    /**
     * @param string $key
     * @param int $step
     * @return int|null
     */
    public function increment(string $key, int $step = 1): ?int
    {
        $result = $this->driver->increment($key, $step);
        $this->event(new CacheWrite($this->driverName, $key, (int)$result, null, !is_null($result)));
        return $result;
    }

    /**
     * @param string $key
     * @param int $step
     * @return int|null
     */
    public function decrement(string $key, int $step = 1): ?int
    {
        $result = $this->driver->decrement($key, $step);
        $this->event(new CacheWrite($this->driverName, $key, (int)$result, null, !is_null($result)));
        return $result;
    }

    /**
     * @param string $key
     * @param mixed $value
     * @param mixed $ttl
     * @return mixed
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function remember(string $key, mixed $value, mixed $ttl = null): mixed
    {
        if (($result = $this->get($key)) !== null) {
            return $result;
        }

        $value = value($value);

        $this->set($key, $value, $ttl);

        return $value;
    }

    public function driver(): CacheDriverInterface
    {
        return $this->driver;
    }

    /**
     * @param object $event
     * @return void
     */
    protected function event(object $event): void
    {
        $this->eventDispatcher?->dispatch($event);
    }
}