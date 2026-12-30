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
            'timeout' => 3.0,
            // 读取超时（秒）；0.0 沿用原生设置，-1 表示无限等待
            'read_timeout' => 0.0,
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
        // 长轮询、订阅等阻塞命令使用的连接：读取超时为 -1，允许等待超过 default_socket_timeout
        'blocking' => [
            'host' => '127.0.0.1',
            'port' => 6379,
            'auth' => null,
            'db' => 0,
            'timeout' => 3.0,
            'read_timeout' => -1.0,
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
| `db` | 数据库编号；`RedisConnection::connect()` 在配置非零库号时执行 `select` |
| `timeout` | `Redis::connect()` 的连接超时秒数（浮点） |
| `read_timeout` | 读取超时秒数。发布配置通过 `REDIS_READ_TIMEOUT` 指定，默认值 0 沿用原生套接字设置，-1 表示无限等待；显式设置的 `Redis::OPT_READ_TIMEOUT` 优先。 |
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
| `min_active` | 首次使用连接池时预创建的连接数（协程环境按配置；同步环境最多 1 条） |
| `max_active` | 连接池上限 |
| `wait_timeout` | 池满时等待空闲连接的秒数，超时抛 `Larmias\Contracts\Pool\PoolException` |
| `heartbeat` | 心跳检测间隔（秒），`0` 关闭；开启后执行 `ping()`，清理失效/超龄连接 |
| `max_idle_time` | 空闲连接最大存活秒数 |
| `max_lifetime` | 连接最大生命周期秒数，`0` 不限制 |

::: warning 运行模式在首次 `get()` 时确定
连接池不再在构造时强制单连接：`Pool` 在首次实际借用（`get()` / `getConnection()`）时根据当前上下文确定模式。协程内使用协程 Channel（可等待、按 `min_active` 预热全部连接）；协程外使用 `SplQueue`（无法等待，池耗尽立即抛 `PoolException`）。

- 池先在协程外创建、后在协程内首次借用时：原有同步通道保留给协程外借用，协程内改用新建的协程通道，互不混用。
- 同步阶段创建的连接是阻塞 socket，不会在协程内借出。
- `Workerman` 的 Fiber 环境下 `isFiber()` 为 `true`，`isTrueAsync()` 返回 `false`，`Pool::isCoroutine()` 返回 `false`，因此按同步通道运行，但 `max_active` 等配置仍按配置生效（不再被强制改成 `1`）。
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

::: warning 未配置的连接名会直接报错
`RedisFactory::get($name)` 读取不到 `redis.connections.<name>` 或配置不是数组时，会抛 `InvalidArgumentException`（`Redis connection [<name>] is not configured.`），不再静默回退到默认实例。`$name` 为 `null` 时使用 `redis.default`（缺省 `default`）。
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
| `connect(): bool` | 创建原生连接、应用 `options`、`auth`、按非零库号执行 `select` |
| `reconnect(): bool` | 先 `close()` 再 `connect()` |
| `close(): bool` | 关闭原生连接 |
| `ping(): bool` | 执行 PING，异常返回 `false` |
| `isConnected(): bool` | 原生连接是否存在且已连接 |
| `getRaw(): ?\Redis` | 获取原生 phpredis 对象 |
| `getConfig(): array` | 当前连接配置 |
| `getDatabase(): int` | 当前跟踪的数据库编号 |
| `setDatabase(int $db)` | 已连接时发送 `SELECT`，失败抛出 `RedisException` |
| `reset(): bool` | 执行 `DISCARD` 清理未提交事务/管道、`UNWATCH` 清除 WATCH，并把数据库恢复到配置的 `db` |
| `isSessionClosed(): bool` | 会话是否已收尾：不在事务/管道中、没有 WATCH、库号与配置一致且未交出原生句柄 |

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

事务、流水线、WATCH、订阅、切库和 `getRaw()` 使用同一条会话连接。协程内的会话在以下情况立即收尾并归还连接：`exec()` / `discard()` 结束事务、`unwatch()`、`select()` 切回配置库、调用 `close()` 或显式调用 `endSession()`；否则持续到协程退出。`close()` 在协程内表示结束当前会话并归还池连接（不关闭 socket），在协程外才关闭同步会话连接。同步调用使用代理持有的独立连接，事务收尾后会尽力归还池化路径，`close()` 结束同步会话。通过 `getConnection()` 手动借出的连接由调用方在 `finally` 中归还；`getConnection(true)` 返回的上下文固定连接只能读取，不得对其 `release()`，结束会话请用 `endSession()`。

会话提前收尾后，之前保存的原生别名（例如 `$tx = $proxy->multi()`）不能继续使用，请始终通过代理发起命令。`getRaw()` 与订阅回调拿到的原生句柄在归还时会关闭连接，后续借用会建立新连接。

长轮询或订阅可使用发布配置中的 `blocking` 连接。队列通过 `redis_name` 选择连接，新版发布配置也支持 `QUEUE_REDIS_CONNECTION=blocking`。该连接使用 phpredis 的读取超时 -1，允许等待超过 PHP 的 `default_socket_timeout`。普通连接可通过 `REDIS_READ_TIMEOUT` 设置有限超时。

### 切换数据库

```php
$redis->select(2);
$redis->set('key', 'value'); // 写入 db 2
```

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
| `getConnection(bool $hasContextConnection = false): RedisConnection` | `true` 时取 Context 中固定的连接（返回值只读，不得 `release()`）；`false` 时从池取一条新连接（调用方负责 release 或由 `__call` 归还） |
| `__call($name, $args)` | 取连接 → 执行命令 → 成功时派发 `CommandExecuted` → 会话收尾则立即归还，否则普通命令用完即还或固定到 Context |
| `shouldUseSameConnection($name)` | 识别事务、流水线、WATCH、切库、订阅及原生连接访问 |
| `endSession()` | 协程内结束当前绑定的会话并归还连接；没有会话时不做任何事 |
| `getContextKey()` | `redis.connections.<name>` |
| `connect/reconnect/close/getRaw/getDatabase/setDatabase` | 显式声明并转发到连接 |

普通命令在当前会话或临时借用的连接上执行。协程结束时归还会话连接。已经交给调用方的原生句柄会在归还时关闭，后续借用会建立新连接。复用连接前会清理事务、流水线与 WATCH，再恢复配置的数据库。

连接池的行为（惰性确定运行模式、协程/同步双通道、首次使用时预热 `min_active`、池满等待 `wait_timeout`、心跳 `ping()` 清理失效/超龄连接、`max_lifetime` 等）与通用连接池一致，详见 [连接池](/components/pool)。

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
| `Larmias\Contracts\Pool\PoolException` | 连接池耗尽且等待 `wait_timeout` 超时（同步环境无法等待，立即抛出） |
| `InvalidArgumentException` | `RedisFactory::get()` 指定的连接名未配置 |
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
- `RedisPool` 没有注册到容器，直接解析会得到未配置的空池；通常通过 `RedisProxy` 使用。
- 事件注册用 `ListenerProviderInterface::on()`，不是 `listen()`。
- 事件只在命令成功后派发。
- 只支持单机 Redis，无 Cluster / Sentinel。
- 未配置的连接名会抛 `InvalidArgumentException`，不再静默回退到默认实例。
