# 锁组件

锁组件（`larmias/lock`）提供基于 Redis 的分布式锁，可用于防止并发重复处理。内置 Redis 驱动保证加锁 / 解锁的原子性与持有者校验。

## 安装与配置

```bash
composer require larmias/lock
```

`LockerServiceProvider` 用 `bindIf` 注册 `LockerInterface` → `Locker`、`LockerFactoryInterface` → `LockerFactory`，并注册配置发布。发布后的 `config/lock.php`：

```php
use function Larmias\Support\env;

return [
    'driver' => \Larmias\Lock\Driver\Redis::class,
    'prefix' => env('LOCK_PREFIX', 'larmias_'),
    'expire' => 30000,          // 锁 TTL，毫秒
    'wait_sleep_time' => 30,    // 阻塞等待的重试间隔，毫秒
    'wait_timeout' => 10000,    // 阻塞等待超时，毫秒
];
```

| 配置 | 默认值 | 说明 |
| --- | --- | --- |
| `driver` | `Redis::class` | 锁驱动类，需实现 `LockerInterface` |
| `prefix` | `larmias_` | 锁键前缀（可用 `LOCK_PREFIX` 覆盖） |
| `expire` | `30000` | 未显式指定 TTL 时的默认锁过期时间，**毫秒** |
| `wait_sleep_time` | `30` | 阻塞轮询间隔，**毫秒** |
| `wait_timeout` | `10000` | 阻塞等待上限，**毫秒**；设为 `0` 表示无限等待 |

Redis 驱动依赖 Redis 组件配置（通过 `RedisFactoryInterface` 获取连接）。

## 锁键 Key

`Larmias\Lock\Key` 封装锁名与 TTL：

```php
use Larmias\Lock\Key;

$key = new Key('my_lock', 30000);   // 构造：name、ttl（毫秒），ttl 必填

$key->getName();    // 'my_lock' —— 原始名称，不含前缀
$key->getTtl();     // 30000 —— 过期时间（毫秒）
$key->setPrefix('app:lock:');       // 设置前缀，返回 void
$key->getKey();     // 'app:lock:my_lock' —— 带前缀的完整键
```

::: warning 方法名
`Key` 没有 `getExpire()`（`ttl` 的 getter 是 `getTtl()`）；`getName()` 返回原始名称，`getKey()` 才是拼接前缀后的完整键。
:::

## 创建锁

```php
use Larmias\Contracts\LockerInterface;
use Larmias\Lock\Key;

// 传字符串键名：TTL 取配置 expire
$locker = $container->make(LockerInterface::class, ['key' => 'my_lock']);

// 传 Key 对象：指定 TTL
$locker = $container->make(LockerInterface::class, ['key' => new Key('my_lock', 60000)]);
```

`LockerInterface` 的方法：

| 方法 | 说明 |
| --- | --- |
| `acquire(): bool` | 尝试加锁一次，失败立即返回 `false`；同一持有者重复加锁会续期并返回 `true` |
| `block(?int $waitTimeout = null): bool` | 阻塞加锁，按 `wait_sleep_time` 轮询直到成功或超时；超时单位毫秒，`null` 用配置 `wait_timeout` |
| `release(): bool` | 释放锁，仅持有者可删除 |

::: warning `block()` 的超时参数
`block(0)` 与 `block(null)` 都会回落到配置的 `wait_timeout`，**不会**无限等待。只有把配置 `wait_timeout` 设为 `0` 才是无限重试直到成功（原型为 `block(?int $waitTimeout = null)`）。
:::

## 基本使用

### 手动加锁与释放

```php
$locker = $container->make(LockerInterface::class, ['key' => 'order:123']);

if ($locker->acquire()) {
    try {
        // 临界区：处理订单
    } finally {
        $locker->release();   // 务必在 finally 中释放，避免异常导致锁无法释放
    }
}
```

### 阻塞加锁

```php
$locker = $container->make(LockerInterface::class, ['key' => 'order:123']);

if ($locker->block()) {                 // 使用默认 wait_timeout
    try { /* ... */ } finally { $locker->release(); }
}

if ($locker->block(5000)) {             // 自定义等待上限 5000 毫秒
    try { /* ... */ } finally { $locker->release(); }
}
```

## LockUtils 静态工具（推荐）

`Larmias\Lock\LockUtils` 从应用容器取 `LockerFactoryInterface`，是日常最简洁的用法：

```php
use Larmias\Lock\LockUtils;
use Larmias\Lock\Key;

// create：创建锁
$locker = LockUtils::create('my_lock');
$locker = LockUtils::create(new Key('my_lock', 60000));

// acquire：加锁后执行回调，自动释放
$ok = LockUtils::acquire('my_lock', function () {
    // 拿到锁后执行
    return true;
});

// block：阻塞加锁，第二参为等待超时（毫秒）
LockUtils::block('my_lock', 5000, function () {
    // 阻塞拿到锁后执行
});

// release：释放锁
LockUtils::release('my_lock');
```

`acquire()` / `block()` 的第一个参数支持 `LockerInterface` 实例、`Key` 或字符串键名。传字符串时 TTL 取配置 `expire`。

回调机制：

- **传回调**：加锁成功后执行回调，并自动 `release()`；回调抛异常时也会释放，然后向外抛出。
- **返回值**：回调返回 `false` 时方法返回 `false`，其余（含 `null`、非布尔值、无回调）返回 `true`；加锁失败返回 `false`。
- **不传回调**：只负责加锁并返回 `bool`，需自行 `release()`（不会自动释放）。

相比手写 `try/finally`，传回调更不易遗漏释放，推荐优先使用。

## 自定义驱动

锁驱动需实现 `LockerInterface`（`acquire()` / `block()` / `release()`）。可继承 `Larmias\Lock\Driver\Driver` 基类，它已提供 `block()` 的轮询实现；若需容器注入依赖，定义 `initialize()` 方法即可（如内置 Redis 驱动注入 `RedisFactoryInterface`）。

`LockerFactory::create(string $name, int $ttl): LockerInterface` 按配置创建驱动实例。
