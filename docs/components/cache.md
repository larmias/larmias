# 缓存

`larmias/cache` 提供基于 `Psr\SimpleCache\CacheInterface` 的统一缓存层，内置 **File / Redis / Memory** 三种驱动，支持缓存标签、缓存事件以及原子字符串存储（CAS）。

整体结构：

```text
Cache 门面 ──▶ CacheInterface（默认 store 的 Cache 实例）
                   │
CacheManager ──────┴──▶ Cache（包装驱动 + 事件派发 + 标签）
                            │
                            ├── File    （文件缓存）
                            ├── Redis   （Redis 缓存）
                            └── Memory  （进程内内存缓存）
```

## 安装与配置

```bash
composer require larmias/cache
```

发布配置 `config/cache.php`（模板见 `src/cache/publish/cache.php`）：

```php
use function Larmias\Support\env;

return [
    'default' => env('CACHE_DRIVER', 'file'),
    'stores' => [
        'file' => [
            'driver' => \Larmias\Cache\Driver\File::class,
            'packer' => \Larmias\Codec\Packer\PhpSerializerPacker::class,
            'expire' => 0,                 // 默认过期秒数，0 表示永不过期
            'path' => null,                // null 时使用系统临时目录
            'prefix' => '',                // 目录前缀（不是键前缀）
            'tag_prefix' => 'tag:',        // 标签索引键前缀
            'cache_sub_dir' => false,      // 是否按哈希前两位建子目录
            'hash_type' => 'md5',          // 键名哈希算法，'' 表示 rawurlencode
        ],
        'redis' => [
            'driver' => \Larmias\Cache\Driver\Redis::class,
            'packer' => \Larmias\Codec\Packer\PhpSerializerPacker::class,
            'expire' => 0,
            'prefix' => '',                // 键前缀
            'tag_prefix' => 'tag:',
            'redisName' => null,           // Redis 连接名，null 用默认连接
            // 或用 handler 传入一个返回 ConnectionInterface 的可调用对象
            // 'handler' => fn ($container) => $container
            //     ->get(\Larmias\Contracts\Redis\RedisFactoryInterface::class)
            //     ->get('default'),
        ],
        // 模板里没有，但源码提供 Memory 驱动，可按需添加
        'memory' => [
            'driver' => \Larmias\Cache\Driver\Memory::class,
            'packer' => \Larmias\Codec\Packer\PhpSerializerPacker::class,
            'expire' => 0,
            'prefix' => '',
            'tag_prefix' => 'tag:',
            'size' => 0,                   // 预留字段，当前实现未使用
        ],
    ],
];
```

`CacheManager` 读取 `cache.default` 与 `cache.stores.<name>`；`default` 决定默认 store。

::: warning 三个驱动都存在
源码包含 `Larmias\Cache\Driver\File`、`Redis`、`Memory`。发布模板只带 File/Redis，Memory 需要手动添加到 `stores`。
:::

::: warning Redis 连接名是 redisName，不是 handler
Redis 驱动配置里：

- `redisName`：Redis 连接名（对应 `config/redis.php` 的 `connections.<name>`），`null` 使用默认连接。
- `handler`：一个**可调用对象**（闭包/函数），调用结果必须是 `ConnectionInterface`；只有它是 `callable` 时才会被调用。

把连接名直接写进 `handler` 不会生效，会回退到默认连接。
:::

::: warning 缓存键不能包含保留字符
驱动统一校验键：必须是非空字符串，且不能包含 `{ } ( ) / \` 这些字符，否则抛 `InvalidCacheKeyException`。层级键请用 `:`、`.`、`-`、`_`（如 `user:1`），不要用 `user/1`。
:::

## 获取缓存实例

`Cache` 门面（`Larmias\Cache\Facade\Cache`）的访问器是 `CacheInterface`，即默认 store：

```php
use Larmias\Cache\Facade\Cache;

$value = Cache::get('key');
Cache::set('key', 'value', 3600);
```

服务提供者注册了以下绑定：

| 容器标识 | 实际对象 |
| --- | --- |
| `CacheManagerInterface` | `CacheManager` |
| `CacheInterface` | 默认 store 的 `Cache` |
| `CacheTagInterface` | 默认 store 的 `Cache` |
| `Psr\SimpleCache\CacheInterface` | 默认 store 的 `Cache` |

切换 store 用管理器：

```php
use Larmias\Cache\Contracts\CacheManagerInterface;

/** @var CacheManagerInterface $manager */
$manager = $container->get(CacheManagerInterface::class);

$cache = $manager->get();          // 默认 store
$cache = $manager->get('redis');   // 指定 store
```

`CacheManager::get(?string $name)` 会按 `cache.stores.<name>` 解析驱动并缓存实例；未配置时抛 `InvalidArgumentException('Cache store [x] is not configured.')`。

`CacheManager::resolve(string $name, array $driverConfig = [])` 可以用临时配置解析一个 store（不进入管理器缓存）：

```php
$cache = $manager->resolve('temp', [
    'driver' => \Larmias\Cache\Driver\File::class,
    'path' => '/tmp/cache-temp',
    'expire' => 60,
]);
```

`Cache` 实例还提供：

```php
$cache->driver();          // 当前 CacheDriverInterface
$cache->tag(['users']);    // 标签处理器
```

## 基本操作（PSR-16）

```php
use Larmias\Cache\Facade\Cache;

Cache::set('key', 'value');              // 使用驱动默认 expire
Cache::set('key', 'value', 3600);        // 3600 秒
Cache::set('key', 'value', new \DateTime('+1 hour'));
Cache::set('key', 'value', new \DateInterval('PT1H'));

$value = Cache::get('key');
$value = Cache::get('key', 'default');
$value = Cache::get('key', fn () => 'computed-default'); // 默认值可以是闭包

Cache::has('key');
Cache::delete('key');
Cache::clear();

// 批量
Cache::setMultiple(['k1' => 'v1', 'k2' => 'v2'], 3600);
$values = Cache::getMultiple(['k1', 'k2'], 'default');
Cache::deleteMultiple(['k1', 'k2']);

// 计数
$count = Cache::increment('counter');     // ?int
$count = Cache::increment('counter', 5);
$count = Cache::decrement('counter');

// 不存在时计算并写入
$value = Cache::remember('user:1', fn () => User::find(1), 3600);
```

### TTL 规则

`$ttl` 支持 `int` 秒、`DateTimeInterface`、`DateInterval`：

- `null`：使用驱动的 `expire` 配置；`expire = 0` 才是永不过期。
- 正数：相对当前时间的秒数。
- `DateTimeInterface` / `DateInterval`：换算为剩余秒数。
- 负数：视为过期，驱动会删除该键。

::: warning null 不等于永久
PSR-16 中 `null` 表示"永久缓存"，但本组件把 `null` 解释为"使用驱动的默认 `expire`"。如果配置了 `expire = 3600`，`set($key, $value)` 会在 1 小时后过期；要永久请显式传 `0` 或把 `expire` 配成 `0`。
:::

### 批量操作是循环实现

`Driver::getMultiple()` / `setMultiple()` / `deleteMultiple()` 都是逐键循环：

- `setMultiple()` / `deleteMultiple()` 始终返回 `true`，即使某个键失败也不会反映；
- Redis 驱动没有使用原生 `MGET` / `MSET`，键多时注意性能。

### 计数与 Redis 的字符串化

`increment()` / `decrement()` 返回 `?int`。不同驱动行为略有差异：

- File / Memory：写入和读取都是整数，`get()` 返回 `int`。
- Redis：为了让 `INCRBY` / `DECRBY` 能工作，整数值按十进制字符串存储；`get()` 返回的是数字字符串（如 `'11'`），不是 `int`。需要整数时自行 `(int)` 转换。

```php
$cache->set('counter', 10);
$cache->increment('counter');   // 11
$cache->get('counter');         // Redis 驱动返回 '11'，File/Memory 返回 11
```

### remember 的空值语义

```php
public function remember(string $key, mixed $value, mixed $ttl = null): mixed
```

`remember()` 先 `get()`，只有返回 `null` 才计算并写入。因此：

- 已缓存的 `null` 与"未命中"无法区分，每次都会重新计算；
- `$value` 为闭包时执行闭包，否则直接使用该值；
- 闭包抛出异常时不会写缓存，异常继续向上抛。

## 缓存标签

`Cache::tag(string|array $tags)` 返回 `CacheTagHandlerInterface`：

```php
$tagged = Cache::tag(['users', 'profiles']);

$tagged->set('user:1', $userData, 3600);
$tagged->remember('user:2', fn () => User::find(2), 3600);

// 单个标签返回成员数组；多个标签返回 [tag => members]
$keys = $tagged->items('users');
$keys = $tagged->items(['users', 'profiles']);

// 清除这些标签下的所有缓存
$tagged->clear();
```

标签实现：

- `set()` 成功后会将该键加入每个标签的索引集合。
- `remember()` 无论是否命中都会把键加入标签索引。
- 标签索引通过驱动的 `sAdd/sMembers/sDel` 维护：Redis 使用原生 Set，File/Memory 把成员数组作为一个普通缓存项存储（键为 `tag_prefix + tag`）。
- `clear()` 会读取每个标签的成员、批量删除缓存键，再删除标签索引。

::: warning 直接 delete() 不会清理标签索引
标签处理器没有 `delete()`。如果通过 `$cache->delete('user:1')` 删除被标记的键，标签索引里仍会保留该键；后续 `clear()` 会尝试删除一个已不存在的键（无害），但 `items()` 仍会返回它，直到标签被清除。
:::

::: tip 标签索引的 TTL 因驱动而异
File/Memory 的 `sAdd()` 走普通 `set()`，会使用驱动的 `expire` 作为标签索引的 TTL；Redis 的 `sAdd()` 使用原生 Set，没有 TTL。默认 `expire = 0` 时两者一致；如果配置了非 0 默认过期时间，File/Memory 的标签索引可能先于业务键过期。
:::

## File 驱动

```php
'file' => [
    'driver' => \Larmias\Cache\Driver\File::class,
    'packer' => \Larmias\Codec\Packer\PhpSerializerPacker::class,
    'expire' => 0,
    'path' => null,                // 缓存根目录，null → sys_get_temp_dir()
    'prefix' => '',                // 目录前缀（rawurlencode 后作为子目录）
    'tag_prefix' => 'tag:',
    'cache_sub_dir' => false,      // 哈希前两位作为子目录
    'hash_type' => 'md5',          // hash_algos() 中的算法；'' 表示 rawurlencode 键名
],
```

文件路径规则（`File::getCacheKey()`）：

```text
path / rawurlencode(prefix) / [hash前2位/] hash(key)
```

- `hash_type = 'md5'`（默认）时，用哈希值作为文件名；
- `hash_type = ''` 时，用 `rawurlencode(key)` 作为文件名；
- `hash_type` 不是合法算法时，首次操作抛 `InvalidArgumentException`；
- `prefix` 是**目录前缀**，不是键前缀；`prefix = 'tenant:one'` 会生成 `path/tenant%3Aone/...`。

其他行为：

- `expire` 是默认 TTL；`set(..., null)` 使用它。
- 负 TTL 会删除对应文件。
- 缓存文件损坏/无法反序列化时，`get()` 会删除该文件并返回默认值。
- 过期读取时惰性删除文件，`cache_sub_dir` 开启时尝试删除空子目录。
- `increment()` 使用文件锁（`flock`）完成读改写，并发安全；打开/加锁失败返回 `null`；已过期的计数从 0 重新开始。
- `delete()` 对不存在的键返回 `true`。
- 实现 `AtomicStringStoreInterface`，支持 `readAtomic()` / `compareAndSwap()`。

::: danger File 的 clear() 会递归删除目录
`File::clear()` 直接递归删除 `path`（配置了 `prefix` 时删除 `path/prefix`）下的所有内容。

如果使用默认配置（`path = null`、`prefix = ''`），`clear()` 会递归清空系统临时目录，可能误删其它程序的临时文件。生产环境务必配置独立的 `path` 和 `prefix`：

```php
'file' => [
    // ...
    'path' => runtime_path() . '/cache',
    'prefix' => 'app',
],
```
:::

## Memory 驱动

```php
'memory' => [
    'driver' => \Larmias\Cache\Driver\Memory::class,
    'packer' => \Larmias\Codec\Packer\PhpSerializerPacker::class,
    'expire' => 0,
    'prefix' => '',
    'tag_prefix' => 'tag:',
    'size' => 0,     // 预留，当前未使用
],
```

特点：

- 基于进程级单例 `Larmias\Support\MemoryCollector`，**只在当前进程内有效**，不跨 worker、不跨请求持久，进程重启即丢失。
- 多个 Memory store 共享同一个 collector，通过 `prefix` 区分键；但 `clear()` 会清空**整个 collector**（包括其它前缀/store 的内存缓存）。
- 过期键惰性删除：`get()/has()` 时检查过期时间。
- 整数在 packer 为 `PhpSerializerPacker` 时按整数存储，`get()` 返回 `int`；其它值走序列化。
- `increment()` 对不存在的键按 0 起算，返回递增后的整数。
- 未提供容量上限（`size` 未使用）。

::: warning Memory 的 clear() 是全局的
`Memory::clear()` 调用 `MemoryCollector::clear()`，会清空当前进程内所有 Memory 缓存，不受本 store 的 `prefix` 限制。
:::

## Redis 驱动

```php
'redis' => [
    'driver' => \Larmias\Cache\Driver\Redis::class,
    'packer' => \Larmias\Codec\Packer\PhpSerializerPacker::class,
    'expire' => 0,
    'prefix' => '',          // 键前缀
    'tag_prefix' => 'tag:',
    'redisName' => 'default' // Redis 连接名
],
```

驱动初始化时：

1. 若 `handler` 是 `callable`，调用它得到 `ConnectionInterface`；
2. 否则从容器取 `RedisFactoryInterface`，执行 `get($redisName ?? null)`。

键结构：

```text
业务键：prefix + key
标签键：prefix + tag_prefix + tag
```

其他行为：

- `set()` 在 `ttl > 0` 时使用 `SETEX`，否则 `SET`。
- `get()` 在 Redis 返回 `false` 时返回默认值，否则 `unpack()`。
- `delete()` 返回 `DEL > 0`，删除不存在的键返回 `false`（与 File 驱动不同）。
- `has()` 使用 `EXISTS`。
- `increment()` / `decrement()` 使用 `INCRBY` / `DECRBY`，键不存在时从 0 开始。
- `sAdd/sMembers` 使用原生 Set；`sDel` 继承 `Driver::sDel`，最终删除标签键。
- `clear()` 调用 `flushDB()`——**清空当前 Redis 数据库的所有键**，不只是缓存前缀下的键。
- 实现 `AtomicStringStoreInterface`，`compareAndSwap()` 使用 Lua 脚本保证原子性。

::: danger Redis 的 clear() 会 flushDB
`Redis::clear()` 是 `$handler->flushDB()`。如果该 Redis 库还存有会话、队列、锁或其它业务数据，会被一并清空。不要把缓存和其它数据混在同一个 db，或避免在生产环境调用 `clear()`。
:::

::: warning Redis 驱动依赖 larmias/redis
`larmias/cache` 本身只依赖 `larmias/contracts`。Redis 驱动需要的 `RedisFactoryInterface` 由 `larmias/redis` 提供；未安装/未注册该组件时，解析 Redis store 会失败。
:::

### 整数与计数器

Redis 驱动对 `int` 做了特殊处理：当 packer 是 `PhpSerializerPacker` 时，整数值直接存十进制字符串，而不是 PHP 序列化串，这样 `INCRBY` / `DECRBY` 才能工作。

副作用是 `get()` 返回数字字符串：

```php
$cache->set('counter', 10, 60);
$cache->increment('counter');   // 11（int）
$cache->get('counter');         // '11'（string）
```

## 直接使用驱动

驱动构造函数为 `__construct(ContainerInterface $container, array $config = [])`，需要容器来实例化 `packer`：

```php
use Larmias\Cache\Driver\File;
use Larmias\Cache\Driver\Memory;
use Larmias\Cache\Driver\Redis;

$file = new File($container, [
    'path' => '/tmp/cache',
    'prefix' => 'app',
    'expire' => 3600,
    'hash_type' => 'md5',
]);

$memory = new Memory($container, [
    'prefix' => 'mem:',
    'expire' => 60,
]);

$redis = new Redis($container, [
    'prefix' => 'cache:',
    'tag_prefix' => 'tag:',
    'redisName' => 'default',
    'expire' => 3600,
]);
```

驱动通用方法：

```php
$driver->get($key, $default);
$driver->set($key, $value, $ttl);
$driver->delete($key);
$driver->has($key);
$driver->clear();
$driver->increment($key, $step);
$driver->decrement($key, $step);
$driver->remember($key, $value, $ttl);

$driver->getCacheKey($key);   // 实际存储键/路径
$driver->getTagKey($tag);     // tag_prefix + tag
$driver->getConfig('expire'); // 读取驱动配置
$driver->getHandler();        // Redis 返回连接对象，其它驱动为 null

$driver->sAdd($tag, $key);
$driver->sMembers($tag);
$driver->sDel($tag);
```

::: tip 直接使用驱动不会派发事件
事件由 `Cache` 包装层派发。直接 new 驱动只具备存储能力；需要事件请用 `new Cache($driver, 'name', $eventDispatcher)` 包一层，或通过 `CacheManager` 获取。
:::

## 原子字符串存储

File / Redis / Memory 都实现了 `Larmias\Contracts\Cache\AtomicStringStoreInterface`：

```php
interface AtomicStringStoreInterface
{
    // 不存在返回 null；读取失败必须抛异常
    public function readAtomic(string $key): ?string;

    // 按字节比较当前值；replacement 为 null 表示删除；ttl=0 表示永久
    public function compareAndSwap(string $key, ?string $expected, ?string $replacement, int $ttl): bool;
}
```

- `$expected === null`：要求键不存在；
- `$expected !== null`：要求当前存储的字符串与 `$expected` 完全一致；
- `$replacement === null`：比较成功后删除；
- `$ttl = 0`：永久；`> 0`：秒级过期；
- 返回 `false` 表示比较失败（值已变化），存储错误抛异常。

实现方式：

| 驱动 | 实现 |
| --- | --- |
| File | 按文件哈希分锁、临时文件写入 + `rename` 原子替换 |
| Redis | Lua 脚本在 Redis 内原子执行比较与写入 |
| Memory | 进程内比较后写入（单进程内可用，不是跨进程原子） |

该接口主要供需要"读-改-写"原子性的场景使用（例如 AI Agent 的消息存储/持久化）。

## 缓存事件

`Cache` 包装层在操作后派发事件，均继承 `Larmias\Cache\Events\CacheEvent`：

| 事件 | 公开字段 |
| --- | --- |
| `CacheRead` | `driverName`、`key`、`value`、`success` |
| `CacheWrite` | `driverName`、`key`、`value`、`second`、`success` |
| `CacheDelete` | `driverName`、`key`、`success` |
| `CacheHas` | `driverName`、`key`、`success` |
| `CacheClear` | `driverName`、`success` |
| `CacheMultipleRead` | `driverName`、`keys`、`values`、`valuesOfSuccess` |
| `CacheMultipleWrite` | `driverName`、`values`、`seconds`、`success` |
| `CacheMultipleDelete` | `driverName`、`keys`、`success` |

说明：

- `driverName` 是 store 名（如 `file`/`redis`），不是驱动类名；
- `CacheRead.success` 为 `!is_null($value)`，缓存了 `null` 也会被视为 miss；
- `CacheWrite.second` 是换算后的 TTL 秒数；`increment/decrement` 触发的事件里 `second = null`；
- `CacheMultipleRead.valuesOfSuccess` 是 `[key => bool]` 的命中映射。

监听器通过 `ListenerProviderInterface::on()` 注册：

```php
use Larmias\Cache\Events\CacheWrite;
use Psr\EventDispatcher\ListenerProviderInterface;

/** @var ListenerProviderInterface $provider */
$provider = $container->get(ListenerProviderInterface::class);

$provider->on(CacheWrite::class, function (CacheWrite $event) {
    // $event->driverName / $event->key / $event->second / $event->success
});
```

::: warning 事件只在经由 Cache 包装层时派发
`CacheManager` 创建的 `Cache` 会注入事件调度器；直接 `new Cache($driver)` 且不传调度器时不会派发。事件注册用 `on()`，不是 `listen()`。
:::

## 异常

| 异常 | 场景 |
| --- | --- |
| `Larmias\Cache\Exception\CacheException` | 驱动层错误，如对非数组缓存执行 `sAdd` |
| `Larmias\Cache\Exception\InvalidCacheKeyException` | 键为空、非字符串或包含 `{}()/\`；实现 PSR-16 `InvalidArgumentException` |
| `InvalidArgumentException` | `CacheManager` 找不到 store；File 驱动哈希算法不支持 |
| `Psr\SimpleCache\InvalidArgumentException` | 上述键校验异常同时满足 PSR-16 接口 |
| `RuntimeException` | 原子存储写入/加锁失败等 |

```php
use Larmias\Cache\Exception\InvalidCacheKeyException;

try {
    $cache->set('bad/key', 'value');
} catch (InvalidCacheKeyException $e) {
    // 键名不合法
}
```

## 与旧文档/常见误解的差异

- **有 Memory 驱动**：`Larmias\Cache\Driver\Memory` 存在，只是发布模板未列出。
- **有 tag_prefix 配置**：`tag_prefix` 默认 `'tag:'`，File/Redis/Memory 都支持。
- Redis store 的连接名配置键是 `redisName`，`handler` 是可调用对象；把连接名写进 `handler` 不会生效。
- 键不能包含 `{ } ( ) / \`，`user/1` 不合法；请用 `user:1`。
- `null` TTL 表示使用驱动默认 `expire`，不是 PSR-16 的永久缓存。
- 批量操作是逐键循环，`setMultiple/deleteMultiple` 总是返回 `true`。
- Redis 的 `get()` 对整数返回数字字符串；File/Memory 返回 `int`。
- File 的 `prefix` 是目录前缀，不是键前缀。
- File 的 `clear()` 递归删除 `path`（或 `path/prefix`），默认配置会清空系统临时目录。
- Memory 的 `clear()` 清空整个进程级 collector。
- Redis 的 `clear()` 执行 `flushDB()`，清空整个数据库。
- 事件注册用 `ListenerProviderInterface::on()`，不是 `listen()`。
