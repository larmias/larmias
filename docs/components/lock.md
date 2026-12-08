# 锁组件

锁组件（`larmias/lock`）提供分布式锁能力，目前内置 Redis 驱动（基于 Lua 脚本保证加锁/解锁原子性），可用于防止并发重复处理。

## 安装与配置

```bash
composer require larmias/lock
```

`LockerServiceProvider` 在 `register()` 中绑定 `LockerInterface` → `Locker`、`LockerFactoryInterface` → `LockerFactory`，并在 `boot()` 中注册配置发布。发布后的 `config/lock.php`：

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
| `prefix` | `larmias_` | 锁键前缀（可通过 `LOCK_PREFIX` 环境变量覆盖） |
| `expire` | `30000` | 未显式指定 TTL 时的默认锁过期时间，**毫秒** |
| `wait_sleep_time` | `30` | `block()` 轮询重试间隔，**毫秒** |
| `wait_timeout` | `10000` | `block()` 未传超时时的默认等待上限，**毫秒** |

Redis 驱动通过 `initialize(RedisFactoryInterface $factory)` 注入 Redis 工厂，因此依赖 Redis 组件配置。

## 核心对象

### Key（锁键）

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
`Key` 没有 `getExpire()` 方法（`ttl` 的 getter 是 `getTtl()`）；`getName()` 返回的是**原始名称**，`getKey()` 才是拼接前缀后的完整键。
:::

### Locker（锁）

`Locker` 是 `LockerInterface` 的实现，构造时接收 `Key|string`、`ConfigInterface`，内部再创建具体驱动。它把 `acquire()` / `block()` / `release()` 转发给驱动，其他方法经 `__call` 一并转发。

```php
use Larmias\Contracts\LockerInterface;
use Larmias\Lock\Key;

// 通过容器创建，传入字符串键名（TTL 取配置 expire）
$locker = $container->make(LockerInterface::class, ['key' => 'my_lock']);

// 或传入 Key 对象指定 TTL
$locker = $container->make(LockerInterface::class, ['key' => new Key('my_lock', 60000)]);
```

`LockerInterface` 的方法：

| 方法 | 说明 |
| --- | --- |
| `acquire(): bool` | 尝试加锁一次，失败立即返回 `false` |
| `block(?int $waitTimeout = null): bool` | 阻塞加锁，按 `wait_sleep_time` 轮询直到成功或超时；超时单位毫秒，`null` 用配置 `wait_timeout` |
| `release(): bool` | 释放锁 |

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

`Larmias\Lock\LockUtils` 提供静态方法，从应用容器（`ApplicationContext`）自动取 `LockerFactoryInterface`，是日常最简洁的用法：

```php
use Larmias\Lock\LockUtils;
use Larmias\Lock\Key;

// create：创建锁
$locker = LockUtils::create('my_lock');
$locker = LockUtils::create(new Key('my_lock', 60000));

// acquire / block：加锁后自动执行回调，并在回调结束或异常时自动释放
LockUtils::acquire('my_lock', function () {
    // 拿到锁后执行；回调返回 false 时 acquire() 返回 false，否则 true
});

LockUtils::block('my_lock', 5000, function () {   // 第二参为等待超时（毫秒）
    // 阻塞拿到锁后执行
});

// release：释放锁
LockUtils::release('my_lock');
```

`acquire()` / `block()` 的回调机制：

- 回调存在时：加锁成功后调用回调，**无论回调正常返回还是抛异常都会执行 `release()`**；异常会向外抛出。
- 回调返回 `false` 时，`acquire()` / `block()` 返回 `false`，其余返回 `true`。
- 不传回调时：只负责加锁并返回 `bool`，需要自行 `release()`。
- 第一个参数也支持直接传入已有的 `LockerInterface` 实例。

这比手写 `try/finally` 更不易遗漏释放，推荐优先使用。

## 自定义驱动

锁驱动需实现 `LockerInterface`（`acquire()` / `block()` / `release()`）。可参考内置 `Redis` 驱动：

- 构造函数 `__construct(ContainerInterface $container, Key $key, array $config = [])`；
- 若需容器注入依赖，定义 `initialize()` 方法，基类/工厂会通过容器调用（Redis 驱动即如此注入 `RedisFactoryInterface`）；
- 用 Lua 脚本保证「判断 + 加锁」和「校验持有者 + 删除」的原子性（见 `Driver\Redis::getLockScript()` / `getUnLockScript()`）。

`LockerFactory::create(string $name, int $ttl): LockerInterface` 负责按配置创建驱动实例。

## 与服务提供者的关系

`LockerServiceProvider`：

- `register()`：`bindIf` 注册 `LockerInterface`、`LockerFactoryInterface`；
- `boot()`：注册配置发布 `publish/lock.php` → `config/lock.php`。

`LockUtils` 依赖 `ApplicationContext::getContainer()`，需在应用容器已初始化后使用。
