# Redis 组件

`larmias/redis` 基于 PHP `redis` 扩展（phpredis）提供连接管理、连接池与代理模式。它不重写 Redis 命令，所有原生命令都通过 `__call` 转发到底层连接，方法名与 phpredis 保持一致。

整体调用链：

```text
Redis（门面式封装）──▶ RedisFactory（按连接名缓存）──▶ RedisProxy（ConnectionInterface 代理）
                                                              │
                                                              ├── RedisPool（连接池）
                                                              └── RedisConnection（包装 phpredis）
```

## 安装与要求

```bash
composer require larmias/redis
```

- PHP `>= 8.1`
- 必须安装并启用 `redis` 扩展（phpredis）
- 依赖 `larmias/pool` 提供连接池
- 当前实现只支持**单机 Redis**，没有 Cluster / Sentinel / 多节点分片逻辑

## 配置

发布配置 `config/redis.php`（模板见 `src/redis/publish/redis.php`）：

```php
use function Larmias\Support\env;

return [
    // 默认连接名
    'default' => env('REDIS_CONNECTION', 'default'),
    'connections' => [
        'default' => [
            'host' => '127.0.0.1',
            'port' => 6379,
            // 密码：null 或空字符串表示不认证
            'auth' => null,
            // 数据库编号，大于 0 时连接后自动 select
            'db' => 0,
            // 连接超时（秒）
            'timeout' => 0.0,
            // 透传给 phpredis setOption() 的选项
            'options' => [],
            'pool' => [
                'min_active' => 1,
                'max_active' => 10,
                'wait_timeout' => 3.0,
                'heartbeat' => 60.0,
                'max_idle_time' => 60.0,
                'max_lifetime' => 0.0,
            ],
        ],
        'cache' => [
            'host' => '127.0.0.1',
            'port' => 6379,
            'auth' => null,
            'db' => 1,
            'timeout' => 1.0,
            'options' => [],
            'pool' => [
                'min_active' => 1,
                'max_active' => 10,
                'wait_timeout' => 3.0,
                'heartbeat' => 60.0,
                'max_idle_time' => 60.0,
                'max_lifetime' => 0.0,
            ],
        ],
    ],
];
```

`RedisFactory` 读取的是 `redis.default` 与 `redis.connections.<name>`，所以配置文件必须发布为 `config/redis.php`（配置键 `redis`）。

::: warning 键名是 auth / db / timeout
不是 `password` / `database` / `connect_timeout` / `min_connections`。连接池键是 `min_active` / `max_active` / `wait_timeout` / `heartbeat` / `max_idle_time` / `max_lifetime`。
:::

### 连接参数说明

| 参数 | 说明 |
| --- | --- |
| `host` | 主机地址 |
| `port` | 端口，默认 `6379` |
| `auth` | 密码；`null` 或 `''` 跳过认证；也可传 `[user, password]` 使用 ACL 账号 |
| `db` | 数据库编号；`RedisConnection::connect()` 仅在 `db > 0` 时执行 `select` |
| `timeout` | `Redis::connect()` 的连接超时秒数（浮点） |
| `options` | `[选项常量 => 值]`，逐个调用 `$redis->setOption()` |
| `pool` | 连接池参数，见下表 |

`options` 常用示例：

```php
'options' => [
    \Redis::OPT_PREFIX => 'app:',
    \Redis::OPT_SERIALIZER => \Redis::SERIALIZER_JSON,
    // 读取超时（phpredis 支持时）
    \Redis::OPT_READ_TIMEOUT => 2.0,
],
```

::: tip 前缀与序列化器建议用 options
phpredis 的 `OPT_PREFIX` 会自动给所有键加前缀，`OPT_SERIALIZER` 负责值的序列化/反序列化；组件本身不做额外包装。
:::

### 连接池参数

| 参数 | 说明 |
| --- | --- |
| `min_active` | 启动时预创建的连接数 |
| `max_active` | 连接池上限 |
| `wait_timeout` | 池满时等待空闲连接的秒数，超时抛 `Larmias\Pool\Exceptions\PoolException` |
| `heartbeat` | 心跳检测间隔（秒），`0` 关闭；开启后执行 `ping()`，清理失效/超龄连接 |
| `max_idle_time` | 空闲连接最大存活秒数 |
| `max_lifetime` | 连接最大生命周期秒数，`0` 不限制 |

::: warning 非协程环境只有单连接
`Larmias\Pool\Pool::initOptions()` 在非协程环境会把 `min_active` / `max_active` 强制设为 `1`。因此连接池参数只在协程运行时生效。
:::

## 获取客户端

最常用的是从容器解析 `Redis`：

```php
use Larmias\Redis\Redis;

/** @var Redis $redis */
$redis = $container->get(Redis::class);

$redis->set('name', 'John');
$redis->get('name');
```

`Redis` 是 `RedisFactory` 的薄封装：

```php
class Redis
{
    protected ?string $name = null;             // 连接名，默认 null（使用 default）
    public function getConnection(): ConnectionInterface;
    public function __call(string $name, array $arguments); // 转发到连接
}
```

因此 `$redis->getConnection()` 返回默认连接的 `RedisProxy`，其他方法经 `__call` 转发。

### 切换连接

`Redis` 的 `$name` 是**受保护属性且没有公开 setter**，直接 `$redis->name = 'cache'` 会因访问受保护属性报错。切换连接有两种方式：

```php
use Larmias\Redis\RedisFactory;

/** @var RedisFactory $factory */
$factory = $container->get(RedisFactory::class);

$cache = $factory->get('cache');   // RedisProxy，参数为 null 时使用 default
$cache->set('key', 'value');
```

或者为连接名定义子类：

```php
class CacheRedis extends \Larmias\Redis\Redis
{
    protected ?string $name = 'cache';
}

$cache = $container->get(CacheRedis::class); // 容器自动注入 RedisFactory
```

::: warning 工厂会缓存代理
`RedisFactory::get($name)` 会按名字缓存 `RedisProxy`，同一个名字返回同一个代理（内部同一个连接池）。首次 `get()` 后配置已固化，之后再修改配置数组不会生效。
:::

::: warning 未配置的连接名不会报错
`RedisFactory::get()` 读取不到 `redis.connections.<name>` 时使用空配置，最终以 `RedisConnection` 的默认值（`127.0.0.1:6379`、无密码、db 0）连接。连接名写错时不会像数据库那样抛"未配置"异常，请自行确认配置。
:::

## 连接对象

`RedisProxy` 与 `RedisConnection` 都实现 `Larmias\Contracts\Redis\ConnectionInterface`（该接口 `@mixin \Redis`）。

### RedisConnection

`Larmias\Redis\Pool\RedisConnection` 是对原生 `\Redis` 的包装，可直接手动使用：

```php
use Larmias\Redis\Pool\RedisConnection;

$connection = new RedisConnection([
    'host' => '127.0.0.1',
    'port' => 6379,
    'auth' => null,
    'db' => 0,
    'timeout' => 1.0,
    'options' => [],
]);

$connection->connect();          // 连接失败抛 RuntimeException，认证/select 失败抛 RedisException
$connection->set('key', 'value'); // __call 转发到原生 \Redis
$connection->getRaw()->set('raw', 'value');

$connection->isConnected();
$connection->ping();             // 异常时返回 false
$connection->getDatabase();      // 当前跟踪的 db
$connection->reset();            // 若当前 db 与配置 db 不一致，重新 select 配置 db
$connection->close();
```

| 方法 | 说明 |
| --- | --- |
| `connect(): bool` | 创建原生连接、应用 `options`、`auth`、按 `db > 0` 执行 `select` |
| `reconnect(): bool` | 先 `close()` 再 `connect()` |
| `close(): bool` | 关闭原生连接 |
| `ping(): bool` | 执行 PING，异常返回 `false` |
| `isConnected(): bool` | 原生连接是否存在且已连接 |
| `getRaw(): \Redis` | 获取原生 phpredis 对象 |
| `getConfig(): array` | 当前连接配置 |
| `getDatabase(): int` | 当前跟踪的数据库编号 |
| `setDatabase(int $db)` | **只更新跟踪值，不发送 SELECT** |
| `reset(): bool` | 把数据库恢复到配置的 `db` |

::: warning setDatabase() 不会切换数据库
`RedisConnection::setDatabase()` 只修改内部 `$database` 标记，不会执行 `SELECT`。真正切换数据库请调用 `select($db)`；代理层会在 `select` 后同步跟踪值。
:::

### 直接使用连接池

`RedisPool` 由 `RedisProxy` 内部创建，**没有在容器中注册**。从容器解析 `RedisPool` 会得到一个没有连接配置的新池，通常不要这么做。确需直接用池时手动创建：

```php
use Larmias\Redis\Pool\RedisPool;

$pool = new RedisPool($container, $poolOptions, $connectionConfig);
$connection = $pool->get();

try {
    $connection->set('key', 'value');
} finally {
    $pool->release($connection);
}
```

## 原生命令

底层就是 phpredis 对象，字符串、哈希、列表、集合、有序集合、Stream、Geo、Bitmap 等命令都可以直接调用，参数与返回值遵循 phpredis：

```php
// 字符串
$redis->set('name', 'John');
$redis->get('name');
$redis->setex('token', 3600, 'abc');
$redis->mset(['k1' => 'v1', 'k2' => 'v2']);
$redis->mget(['k1', 'k2']);
$redis->incr('counter');
$redis->expire('name', 3600);
$redis->ttl('name');

// 哈希
$redis->hSet('user:1', 'name', 'John');
$redis->hMSet('user:2', ['name' => 'Jane', 'age' => 20]);
$redis->hGetAll('user:1');
$redis->hIncrBy('user:1', 'age', 1);

// 列表 / 集合 / 有序集合
$redis->lPush('queue', 'task');
$redis->lPop('queue');
$redis->lRange('queue', 0, -1);
$redis->sAdd('tags', 'php');
$redis->sMembers('tags');
$redis->zAdd('rank', 100, 'player1');
$redis->zRange('rank', 0, -1, true); // withScores

// Stream
$id = $redis->xAdd('stream:orders', '*', ['order_id' => 1]);
$redis->xRead(['stream:orders' => '$'], 10, 1000);
```

具体参数以 [phpredis 文档](https://github.com/phpredis/phpredis) 为准。组件只负责连接、池化与代理，不改变命令语义。

## 事务、管道与订阅

### MULTI / EXEC

```php
$redis->multi();
$redis->set('a', '1');
$redis->set('b', '2');
$result = $redis->exec();
```

### WATCH 乐观锁

```php
$redis->watch('balance');
$redis->multi();
$redis->decrBy('balance', 100);
$result = $redis->exec();   // 被其它客户端修改时返回 false
$redis->unwatch();
```

### 管道

```php
$pipe = $redis->pipeline();
$pipe->set('a', '1');
$pipe->get('a');
$results = $pipe->exec();
```

### 订阅

```php
$redis->publish('channel:news', 'hello');

$redis->subscribe(['channel:news'], function ($redis, $channel, $message) {
    // 处理消息
});

$redis->psubscribe(['channel:*'], function ($redis, $pattern, $channel, $message) {
    // 模式订阅
});
```

::: warning 事务/管道的连接固定机制
`RedisProxy::__call()` 对 `multi`、`pipeline`、`select` 三个命令会把当前连接写入 Context（键 `redis.connections.<name>`），后续命令复用同一连接，并在协程结束时通过 `defer` 归还：

- 协程环境：事务/管道/`select` 的上下文连接会保持到当前协程结束，其它协程不会拿到它。
- 非协程环境：没有 `defer`，连接会立即归还；但此时池只有一条连接，后续命令仍会拿到同一物理连接，所以 MULTI/管道可以串行工作。

因此请把 `multi()` 到 `exec()` 放在同一个协程内完成，不要跨协程共享事务状态。
:::

::: warning WATCH 不在上下文固定名单中
`shouldUseSameConnection()` 只包含 `multi` / `pipeline` / `select`，`watch` 调用后会立即归还连接。协程多连接池下，`watch()` 与后续 `multi()` 可能落在不同连接，导致乐观锁失效。

需要 WATCH 时，请独占一条连接：

```php
/** @var \Larmias\Redis\RedisProxy $proxy */
$proxy = $factory->get('default');
$connection = $proxy->getConnection();   // 从池取出，不自动归还

try {
    $connection->watch('balance');
    $connection->multi();
    $connection->decrBy('balance', 100);
    return $connection->exec();
} finally {
    $connection->release();
}
```
:::

::: tip subscribe 是阻塞命令
`subscribe()` / `psubscribe()` 会阻塞当前执行流直到退订，期间独占连接。消费端建议使用独立连接（例如单独配置一个 `subscriber` 连接），不要与高频业务命令共用。
:::

### 切换数据库

```php
$redis->select(2);
$redis->set('key', 'value'); // 写入 db 2
```

::: warning select 在非协程下不会持久
`select()` 会把连接固定到当前协程；协程结束后连接归还，池在下次取连接时会调用 `RedisConnection::reset()` 把数据库恢复为配置的 `db`。因此在非协程环境（或跨协程）不要依赖 `select` 的持久效果；需要固定 db 请在配置中为不同连接指定不同 `db`。
:::

## 代理与连接池

`RedisServiceProvider` 只绑定 `RedisFactoryInterface` → `RedisFactory`，`Redis` 由容器自动装配。

`RedisFactory` 按连接名缓存 `RedisProxy`；每个代理内部持有一个 `RedisPool`：

```text
RedisFactory
  └── proxies['default'] = RedisProxy
          ├── RedisPool（min/max/heartbeat...）
          └── Context（协程上下文，用于固定连接）
```

`RedisProxy` 的关键行为：

| 成员 | 说明 |
| --- | --- |
| `getConnection(bool $hasContextConnection = false): RedisConnection` | `true` 时取 Context 中固定的连接；`false` 时从池取一条新连接（调用方负责 release 或由 `__call` 归还） |
| `__call($name, $args)` | 取连接 → 执行命令 → 成功时派发 `CommandExecuted` → 归还或将连接固定到 Context |
| `shouldUseSameConnection($name)` | 仅 `multi` / `pipeline` / `select` 返回 `true` |
| `getContextKey()` | `redis.connections.<name>` |
| `connect/reconnect/close/getRaw/getDatabase/setDatabase` | 显式声明并转发到连接 |

::: tip 连接如何归还
`__call()` 在 `finally` 中归还连接：

- 如果该命令需要固定连接（`multi` / `pipeline` / `select`），协程下写入 Context 并 `defer` 到协程结束归还；非协程立即归还。
- 其它命令执行完立即 `release()` 回池。
- 命令抛异常时也会归还，但不会派发 `CommandExecuted`。
:::

连接池的行为（预创建 `min_active`、池满等待 `wait_timeout`、心跳 `ping()` 清理失效/超龄连接、`max_lifetime` 等）与通用连接池一致，详见 [连接池](/components/pool)。

## 事件

每条命令成功执行后，`RedisProxy` 会派发 `Larmias\Redis\Events\CommandExecuted`：

```php
namespace Larmias\Redis\Events;

class CommandExecuted
{
    public function __construct(
        public string $connection, // 连接名（配置里的 name）
        public string $command,    // 命令名，如 set / get / hGetAll
        public array $args = []    // 原始参数
    ) {}
}
```

监听器通过 `ListenerProviderInterface::on()` 注册：

```php
use Larmias\Redis\Events\CommandExecuted;
use Psr\EventDispatcher\ListenerProviderInterface;

/** @var ListenerProviderInterface $provider */
$provider = $container->get(ListenerProviderInterface::class);

$provider->on(CommandExecuted::class, function (CommandExecuted $event) {
    echo $event->connection . ' > ' . $event->command . PHP_EOL;
});
```

::: warning 事件只在命令成功后派发
`RedisProxy::__call()` 先执行命令、再 `dispatch()`。命令抛异常时不会派发事件；被固定的 `multi` / `pipeline` 也只为这些命令本身各派发一次事件，队列中的子命令不会单独触发。
:::

事件派发依赖容器中已绑定 `Psr\EventDispatcher\EventDispatcherInterface`。`RedisProxy` 构造时通过 `$container->has()` 检查，未绑定则不派发（不会报错）。

## 异常

| 异常 | 触发场景 |
| --- | --- |
| `RedisException` | phpredis 原生异常，如认证失败、命令错误、连接中断 |
| `RuntimeException` | `RedisConnection::connect()` 返回失败时抛出 `Connection connect failed.` |
| `Larmias\Pool\Exceptions\PoolException` | 连接池耗尽且等待 `wait_timeout` 超时 |
| `Error` | 访问受保护的 `$name`、对未连接对象执行命令等 PHP 运行时错误 |

```php
use RedisException;

try {
    $redis->set('key', 'value');
} catch (RedisException $e) {
    // 连接失败、命令错误等
}
```

## 与旧文档/常见误解的差异

- `Redis` **有**受保护的 `$name` 属性，但没有公开 setter；不能在外部通过 `$redis->name = 'x'` 切换连接，请用 `RedisFactory::get($name)` 或子类覆写。
- `setDatabase()` 只更新跟踪值，不会执行 `SELECT`；切换数据库用 `select()`。
- `RedisPool` 没有注册到容器，直接解析会得到未配置的空池；通常通过 `RedisProxy` 使用。
- 事件注册用 `ListenerProviderInterface::on()`，不是 `listen()`。
- 事件只在命令成功后派发。
- `WATCH` 不在上下文固定名单中，协程多连接下需独占连接。
- `select()` 在非协程环境会在连接归还时被 `reset()` 恢复为配置的 `db`。
- 只支持单机 Redis，无 Cluster / Sentinel。
- `timeout` 是连接超时；读取超时请通过 `options` 设置（如 phpredis 支持的 `OPT_READ_TIMEOUT`）。
- 未配置的连接名不会报错，会以默认 `127.0.0.1:6379` 连接。
