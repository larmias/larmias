<?php

declare(strict_types=1);

namespace LarmiasTest\Throttle;

use Closure;
use InvalidArgumentException;
use Larmias\Config\Config;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Throttle\Driver\CounterFixed;
use Larmias\Throttle\Driver\CounterSlider;
use Larmias\Throttle\Driver\Driver;
use Larmias\Throttle\Driver\LeakyBucket;
use Larmias\Throttle\Driver\TokenBucket;
use Larmias\Throttle\Throttle;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ThrottleTest extends TestCase
{
    public function testSetWaitSecondsIsStored(): void
    {
        $context = new ArrayContext();
        $driver = new class(new ArrayCache(), $context) extends Driver {
            public function allow(string $key, float $microTime, int $maxRequests, int $duration): bool
            {
                return true;
            }
        };

        $this->assertSame(7, $driver->setWaitSeconds(7));
        $this->assertSame(7, $driver->getWaitSeconds());
    }

    public function testCounterFixedCountsRequests(): void
    {
        $cache = new ArrayCache();
        $driver = new CounterFixed($cache, new ArrayContext());

        $this->assertTrue($driver->allow('key', 1000.0, 2, 60));
        $this->assertSame(1, $cache->get('key'));
        $this->assertTrue($driver->allow('key', 1001.0, 2, 60));
        $this->assertSame(2, $cache->get('key'));
        $this->assertFalse($driver->allow('key', 1002.0, 2, 60));
    }

    public function testFixedWindowWaitMatchesResetTime(): void
    {
        $driver = new CounterFixed(new ArrayCache(), new ArrayContext());
        $this->assertTrue($driver->allow('key', 120.0, 1, 60));
        $this->assertFalse($driver->allow('key', 120.0, 1, 60));
        $this->assertSame(60, $driver->getWaitSeconds());
        $this->assertFalse($driver->allow('key', 179.0, 1, 60));
        $this->assertSame(1, $driver->getWaitSeconds());
    }

    public function testTokenBucketReportsBalanceAfterConsumption(): void
    {
        $driver = new TokenBucket(new ArrayCache(), new ArrayContext());
        foreach ([[120.0, true, 1], [120.0, true, 0], [120.0, false, 0], [125.0, true, 0]] as [$time, $allow, $remaining]) {
            $this->assertSame($allow, $driver->allow('key', $time, 2, 10));
            $this->assertSame($remaining, 2 - $driver->getCurRequests());
        }
        $this->assertSame(0, $driver->getWaitSeconds());
    }

    public function testCounterSliderDropsExpiredRequests(): void
    {
        $driver = new CounterSlider(new ArrayCache(), new ArrayContext());

        $this->assertTrue($driver->allow('key', 1000.0, 2, 10));
        $this->assertTrue($driver->allow('key', 1001.0, 2, 10));
        $this->assertFalse($driver->allow('key', 1002.0, 2, 10));
        $this->assertGreaterThan(0, $driver->getWaitSeconds());
        $this->assertTrue($driver->allow('key', 1012.0, 2, 10));
        $this->assertSame(0, $driver->getWaitSeconds());
        $this->assertSame(1, $driver->getCurRequests());
    }

    public function testTokenBucketAndLeakyBucket(): void
    {
        $token = new TokenBucket(new ArrayCache(), new ArrayContext());
        $this->assertTrue($token->allow('key', 1000.0, 2, 10));
        $this->assertTrue($token->allow('key', 1001.0, 2, 10));
        $this->assertFalse($token->allow('key', 1001.5, 2, 10));

        $leaky = new LeakyBucket(new ArrayCache(), new ArrayContext());
        $this->assertTrue($leaky->allow('key', 1000.0, 2, 10));
        $this->assertFalse($leaky->allow('key', 1004.0, 2, 10));
        $this->assertTrue($leaky->allow('key', 1005.0, 2, 10));
    }

    public function testThrottleExposesAllowInfo(): void
    {
        $context = new ArrayContext();
        $driver = new CounterSlider(new ArrayCache(), $context);
        $container = $this->createMock(ContainerInterface::class);
        $container->method('make')->willReturn($driver);
        $throttle = new Throttle($container, $context, new Config(['throttle' => ['prefix' => 'test:']]));

        $this->assertTrue($throttle->allow('user', [2, 10]));
        $info = $throttle->getAllowInfo();

        $this->assertSame(2, $info['max_requests']);
        $this->assertSame(10, $info['expire']);
        $this->assertSame(1, $info['remaining']);
        $this->assertArrayHasKey('wait_seconds', $info);
    }

    public function testEmptyRateLimitIsAllowed(): void
    {
        $context = new ArrayContext();
        $driver = new CounterSlider(new ArrayCache(), $context);
        $container = $this->createMock(ContainerInterface::class);
        $container->method('make')->willReturn($driver);
        $throttle = new Throttle($container, $context, new Config());

        $this->assertTrue($throttle->allow('user'));
        $this->assertTrue($throttle->allow('user', [1, 10]));
        foreach ([[1], [0, 1], [1, 0], [-1, 1], [1, -1], ['1', 60], [1, null]] as $rule) {
            try {
                $throttle->allow('user', $rule);
                self::fail('Expected invalid rule to be rejected');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('user', $e->getMessage());
                self::assertSame([], $throttle->getAllowInfo());
            }
        }
    }
}

class ArrayCache implements CacheInterface
{
    public array $items = [];

    public function get($key, $default = null)
    {
        return $this->items[$key] ?? $default;
    }

    public function set($key, $value, $ttl = null)
    {
        $this->items[$key] = $value;
        return true;
    }

    public function delete($key)
    {
        unset($this->items[$key]);
        return true;
    }

    public function clear()
    {
        $this->items = [];
        return true;
    }

    public function getMultiple($keys, $default = null)
    {
        return [];
    }

    public function setMultiple($values, $ttl = null)
    {
        return true;
    }

    public function deleteMultiple($keys)
    {
        return true;
    }

    public function has($key)
    {
        return isset($this->items[$key]);
    }
}

class ArrayContext implements ContextInterface
{
    public array $items = [];

    public function get(string $id, mixed $default = null, ?int $cid = null): mixed
    {
        return $this->items[$id] ?? $default;
    }

    public function set(string $id, mixed $value, ?int $cid = null): mixed
    {
        return $this->items[$id] = $value;
    }

    public function remember(string $id, Closure $closure, ?int $cid = null): mixed
    {
        return $this->items[$id] ??= $closure();
    }

    public function has(string $id, ?int $cid = null): bool
    {
        return isset($this->items[$id]);
    }

    public function destroy(string $id, ?int $cid = null): void
    {
        unset($this->items[$id]);
    }

    public function inCoroutine(): bool
    {
        return false;
    }

    public function inFiber(): bool
    {
        return false;
    }
}
