# 连接池

`larmias/pool` 提供统一的连接池：协程环境下按需新建、复用到上限、空闲与超龄回收、心跳探活。Redis、数据库、TCP 客户端的连接池都继承自它。

整个包只有三个类：

```text
Pool（abstract）
 ├── 选项与生命周期：initOptions / initialize / close / __destruct
 ├── 连接策略：get / release / getConnection / disConnection
 ├── 回收策略：startHeartbeat → checkLifetime / checkMaxIdleTime
 ├── Channel（容量 = max_active）
 │      ├── 协程：引擎 Channel（push 带 1ms 超时、pop 可阻塞等待）
 │      └── 非协程：SplQueue（push 恒成功、pop 不阻塞）
 └── Connection（abstract，保存 pool / connectTime / lastActiveTime，实现 release/reset/ping）
```

契约都在 `larmias/contracts` 里：`Pool\PoolInterface`、`Pool\ConnectionInterface`、`Pool\PoolException`、`Coroutine\ChannelInterface`、`Coroutine\ChannelFactoryInterface`、`TimerInterface`、`ContextInterface`。

## 安装

```bash
composer require larmias/pool
```

`composer.json` 只声明了 `php >= 8.1` 与 `larmias/contracts`，Channel、定时器、协程能力全部来自运行时容器，因此**必须运行在 Larmias 应用内**。

## 运行环境：容器必须提供的东西

`Pool` 的构造函数会从容器解析：

| 依赖 | 时机 | 说明 |
|---|---|---|
| `ContextInterface` | 构造时 | 判断是否处于协程（`inCoroutine()` / `inFiber()`） |
| `TimerInterface` | 构造时 | 心跳定时器 `tick()` |
| `CoroutineInterface` | 构造时，仅协程环境 | 异步预热、异步断连、`close()` 的 drain |
| `ChannelFactoryInterface` | `initialize()` 时 | 创建容量为 `max_active` 的 Channel |

这些绑定由引擎的 `Worker::bind()` 统一完成——`ContextInterface` / `TimerInterface` / `CoroutineInterface` 指向当前引擎驱动（Swoole、WorkerMan）的实现，`ChannelFactoryInterface` 指向 `Larmias\Coroutine\ChannelFactory`，其底层 Channel 由驱动的 Channel 类提供。

所以在普通 PHP-FPM 或裸脚本里 `new Pool(...)` 会因为拿不到这些绑定而失败；请通过引擎启动应用，或在测试里手动向容器绑定假的实现。

## 配置项

`Pool::$options` 的默认值：

```php
[
    'min_active' => 1,
    'max_active' => 10,
    'wait_timeout' => 3.0,
    'max_idle_time' => 60.0,
    'max_lifetime' => 0.0,
    'heartbeat' => 0.0,
    'close_on_destruct' => false,
]
```

| 选项 | 类型 | 说明 |
|---|---|---|
| `min_active` | int | 构造时预建的连接数；空闲回收也不会让总数低于它 |
| `max_active` | int | 池容量，同时是 Channel 的 size，连接总数上限 |
| `wait_timeout` | float（秒） | 池满时 `pop()` 的等待时间；心跳回收时 `pop()` 也用这个值 |
| `max_idle_time` | float（秒） | 空闲超过该时长的连接会被回收（受 `min_active` 保护） |
| `max_lifetime` | float（秒） | 连接存活上限，`0` 表示不限；判定条件是严格大于 |
| `heartbeat` | float（秒） | 心跳间隔，`<= 0` 关闭心跳；内部换算成毫秒传给 `tick()` |
| `close_on_destruct` | bool | 析构时是否自动 `close()`，默认关闭（池通常活得比对象久） |

选项通过 `array_merge` 覆盖默认值，未传的键保持默认。

::: warning 非协程环境会被强制改成单连接
`initOptions()` 判定为非协程时，直接覆盖：

```php
if (!$this->isCoroutine()) {
    $this->options['min_active'] = 1;
    $this->options['max_active'] = 1;
}
```

也就是说传统同步环境下面传 `min_active=5, max_active=10` 也不会生效（实测 `getOptions()` 返回 1/1），池退化成「一个连接排队用」，不存在并发复用。

判定函数是 `context->inCoroutine() && !context->inFiber()`，两个条件的含义要分开看：

| 环境 | `inCoroutine()` | `inFiber()` | 结果 |
|---|---|---|---|
| Swoole 协程内 | 当前协程 id > 0 | 恒 `false` | 正常池化 |
| Swoole 主进程/非协程 | `false` | `false` | 单连接 |
| WorkerMan + Fiber 事件循环 | 协程内 `true` | **`true`** | **被当作非协程，单连接** |
| WorkerMan 其他模式 | 视 Workerman 版本 | 视事件循环 | 按上两行规则 |

WorkerMan 用 Fiber 事件循环时 `inFiber()` 返回 `true`，于是连接池同样退化为单连接——这是当前实现的取舍，选型时要留意。
:::

## 创建连接池

继承 `Pool` 并实现 `createConnection()`（该方法在 `PoolInterface` 中声明，`Pool` 不提供默认实现）：

```php
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Pool\ConnectionInterface;
use Larmias\Pool\Pool;

class MyPool extends Pool
{
    public function __construct(ContainerInterface $container, array $options = [], protected array $config = [])
    {
        parent::__construct($container, $options);
    }

    public function createConnection(): ConnectionInterface
    {
        return new MyConnection($this->config);
    }
}

$pool = new MyPool($container, [
    'min_active' => 1,
    'max_active' => 10,
    'heartbeat' => 30.0,
    'max_idle_time' => 60.0,
], ['dsn' => '...']);
```

构造过程是固定顺序：

1. 解析 `ContextInterface`、`TimerInterface`（协程环境再解析 `CoroutineInterface`）；
2. `initOptions()` 合并默认值，必要时强制单连接；
3. `initialize()`：创建 Channel → 启动心跳 → 预建 `min_active` 个连接。

::: tip 协程下预热是异步的
`initialize()` 在协程环境会把预建逻辑丢进 `coroutine->create()`，构造返回时预热可能还没跑完，紧接着读取 `getIdleCount()` / `getConnectionCount()` 会偏小。非协程环境是同步执行，构造完就能看到 `min_active` 个空闲连接。

依赖预热结果的代码（健康检查、状态输出）应当放在首次业务请求之后，或自己先 `get()` 一次。
:::

## 取连接与归还

```php
$connection = $pool->get();
try {
    $connection->query('SELECT 1');
} finally {
    $connection->release();   // 等价于 $pool->release($connection)
}
```

**必须放在 `finally` 里**。`get()` 已经把 `connectionCount` 加一，连接丢失后既不会回到池里，也不会被回收，最终池会持续「看起来满但没连接可用」。

### `get()` 的完整流程

```text
Channel 非空 ?
 ├── 是 → pop() 取一个
 │        ├── isConnected() → reset() 后返回
 │        └── 不健康 → disConnection() 并新建一个返回
 └── 否 → connectionCount < max_active ?
          ├── 是 → getConnection() 新建后直接返回（不调用 reset）
          └── 否 → pop(wait_timeout) 阻塞等待
                   ├── 拿到 → 同上做健康检查
                   └── 超时 → 抛 PoolException
```

几个容易忽略的点：

- **`reset()` 只在「从池里取出旧连接」时调用**，新建的连接不会走 `reset()`。
- **`pop()` 回来的连接如果 `isConnected() === false`，会被关闭并立刻新建一个**，调用方无感知。
- 新建连接的顺序固定：`setPool()` → `setLastActiveTime()` → `setConnectTime()` → `connect()` → `connectionCount++`。

池耗尽时的异常：

```php
throw new PoolException('Connection pool exhausted. Cannot establish new connection before wait timeout.');
```

`PoolException` 继承 `RuntimeException`，在 `Larmias\Contracts\Pool` 命名空间下。

::: danger 非协程下池耗尽抛的不是 PoolException
非协程环境 Channel 退化为 `SplQueue`，`pop()` 直接 `shift()` 空队列，抛的是 `RuntimeException: Can't shift from an empty datastructure`，而且**不会等待** `wait_timeout`（实测耗时 0.1ms）。业务里如果同时要兼容两种环境，请统一捕获 `RuntimeException`，或先判断 `getIdleCount()`。
:::

### `release()` 的行为

```text
Channel 已满 ?
 ├── 是 → disConnection()，连接被关闭丢弃（不会放回池）
 └── 否 → setLastActiveTime(time()) → push()
          └── push 失败 → disConnection()
始终 return true
```

注意三点：

1. **`release()` 不调用 `reset()`**，重置发生在下一次 `get()`。所以连接的脏状态（未提交事务、`SELECT` 切过的库、`MULTI` 未 `EXEC`）要由连接自己的 `reset()` 负责清理。
2. **`release()` 永远返回 `true`**，即使连接被丢弃。不要用它判断「是否成功归还」。
3. **重复 `release()` 不会报错，但会把同一个连接放进池里两次**（只在 Channel 未满时），之后两个调用方可能拿到同一个连接并发使用。请保证一次 `get()` 只对应一次 `release()`。

## 心跳与回收

`heartbeat > 0` 时注册毫秒定时器：

```php
$this->heartbeatId = $this->timer->tick(intval($this->options['heartbeat'] * 1000), function () {
    $this->checkLifetime();
    $this->checkMaxIdleTime();
});
```

### `checkLifetime()`：探活 + 超龄

逐个把当前空闲连接弹出检查，任一条件成立即断连：

```php
!$connection->isConnected()
|| !$connection->ping()
|| ($lifetime > 0 && time() - $connection->getConnectTime() > $lifetime)
```

不满足的放回 Channel。因为只在空闲连接上操作，正在被借用的连接不会被中途关闭。

### `checkMaxIdleTime()`：空闲裁剪

在 `connectionCount > min_active` 且 Channel 非空的前提下，弹出空闲连接：

- `now - lastActiveTime < max_idle_time`：先暂存；
- 否则断连回收。

最后把暂存的连接统一 `push()` 回去。由于判断用的是 `connectionCount`（含被借出的）与 `min_active` 比较，池不会因为回收而少于 `min_active`。

::: warning `ping()` 抛异常会打断心跳
`checkLifetime()` 没有 try/catch，`ping()` 里抛出的异常会直接冒泡到定时器回调。自定义连接务必自己吞掉异常并返回 `false`：

```php
public function ping(): bool
{
    try {
        return (bool)$this->client->ping();
    } catch (Throwable) {
        return false;
    }
}
```

`RedisConnection::ping()` 已经是这个写法；`Connection` 基类的默认实现直接 `return true`，意味着「不覆写就永远不会被心跳淘汰」。
:::

## 监控与关闭

```php
$pool->getConnectionCount();   // 已创建连接总数（含正在被借出的）
$pool->getIdleCount();         // 空闲连接数 = Channel 当前长度
$pool->getOptions();           // 生效后的配置（注意非协程已被改成 1/1）
$pool->close();
```

| 方法 | 位置 | 说明 |
|---|---|---|
| `getConnectionCount(): int` | 仅 `Pool` 具体类 | 自增于 `getConnection()`，自减于 `disConnection()` |
| `getIdleCount(): int` | 仅 `Pool` 具体类 | `Channel::length()` |
| `getOptions(): array` | 仅 `Pool` 具体类 | 合并并修正后的选项 |
| `createConnection()` / `get()` / `release()` / `close()` | `PoolInterface` | 接口只声明了这四个 |

用 `PoolInterface` 做类型约束时拿不到前三个方法，需要监控就按 `Pool` 或自定义接口约束。

### `close()` 的语义

```text
已关闭 → 直接 return true（幂等）
标记 closed
删除心跳定时器（heartbeatId > 0 时）
协程：coroutine->create(drain)  非协程：同步 drain
drain：循环 pop 直到 Channel 空 → 逐个 disConnection() → Channel::close()
```

未归还的连接（正被业务持有）不会在这次 drain 中被关闭，也不在 Channel 里；它们仍持有 `$pool` 引用，`release()` 时会发现 Channel 已满/已关闭而被丢弃。

::: danger 关闭后的池仍能取到新连接
`get()` 没有检查 `closed` 标志。`close()` 之后再次 `get()`，如果 Channel 已空且 `connectionCount < max_active`，会**照常新建连接**并成功返回（实测 `getConnectionCount()` 又变成 1）。非协程下 SplQueue 的 `close()` 更是空操作。

正确做法是把池当作一次性对象：关闭后从容器/属性里移除引用，不要再复用；需要重建就 new 一个新池。
:::

## 实现自定义连接

继承 `Larmias\Pool\Connection`，基类已提供 `release()` / `reset()` / `ping()` / `getPool()` / `setPool()` / 时间字段：

```php
use Larmias\Pool\Connection;
use Throwable;

class MyConnection extends Connection
{
    private mixed $client = null;

    public function __construct(private array $config = [])
    {
    }

    public function connect(): bool
    {
        $this->client = /* 建立真实连接 */;
        if (!$this->client) {
            // 必须抛异常，见下方说明
            throw new \RuntimeException('connect failed');
        }
        return true;
    }

    public function isConnected(): bool
    {
        return $this->client !== null;
    }

    public function reset(): bool
    {
        // 清理会话状态：回滚未提交事务、切回默认库、退出 MULTI 等
        return true;
    }

    public function ping(): bool
    {
        try {
            return (bool)$this->client->ping();
        } catch (Throwable) {
            return false;
        }
    }

    public function close(): bool
    {
        $this->client = null;   // 必须幂等
        return true;
    }
}
```

四个硬性约定：

| 约定 | 原因 |
|---|---|
| `connect()` 失败**必须抛异常** | `Pool::getConnection()` 写的是 `$connection->connect();`，**完全忽略返回值**。返回 `false` 的连接同样会被计数并交给业务（实测 `getConnectionCount()` 正常增加到 1），第一次用就炸 |
| `ping()` 必须自己吞异常 | 心跳回调没有 try/catch，异常会打断后续回收 |
| `close()` 必须幂等且不抛 | `disConnection()` 会 try/catch 掉 `Throwable`，但池内部状态已经先减了计数，重复关闭不应报错 |
| `reset()` 负责清脏状态 | `release()` 不重置，下一次 `get()` 复用前才会调 `reset()` |

`ConnectionInterface` 的完整方法清单：

```php
public function connect(): bool;
public function reset(): bool;
public function ping(): bool;
public function isConnected(): bool;
public function close(): bool;
public function release(): bool;                 // 基类已实现：$this->pool->release($this)
public function getPool(): PoolInterface;
public function setPool(PoolInterface $pool): void;
public function getConnectTime(): int;
public function setConnectTime(int $connectTime): void;
public function getLastActiveTime(): int;
public function setLastActiveTime(int $lastActiveTime): void;
```

::: tip 自定义连接不要自己 `new` 出来直接用
`getConnection()` 会在 `connect()` 之前注入 `setPool()` 与时间戳；手工 new 的连接没有 pool 引用，`release()` 会直接因未初始化属性报错。
:::

## Channel：池的存储结构

`Larmias\Pool\Channel` 是池内部对两种存储的统一包装，一般不直接用：

| 方法 | 协程实现 | 非协程实现 |
|---|---|---|
| `push($conn): bool` | 引擎 Channel，**超时 0.001 秒**，满则返回 `false` | `SplQueue::push()`，恒 `true`（上限由 `isFull()` 保护） |
| `pop($timeout): ?ConnectionInterface` | 引擎 Channel，可阻塞 `$timeout` 秒 | `SplQueue::shift()`，空队列**抛 RuntimeException** |
| `isEmpty()` / `isFull()` / `length()` | 透传 | `SplQueue` 的 `isEmpty()` / `count() >= size` / `count()` |
| `close()` | 关闭引擎 Channel | 空操作 |

两个实现细节解释了前面的现象：

- `push()` 用 1ms 超时而不是 `wait_timeout`，所以 `release()` 遇到满池是「快速丢弃」而不是等 3 秒；
- 非协程 `pop()` 没有超时概念，池满时立刻抛异常，不会等 `wait_timeout`。

## 内置连接池

| 连接池 | 连接实现 | 由谁创建 |
|---|---|---|
| `Larmias\Redis\Pool\RedisPool` | `RedisConnection`（封装 phpredis） | `RedisProxy::__construct()` |
| `Larmias\Database\Pool\DbPool` | `MysqlConnection` / `SqliteConnection` / 自定义 `type` 类 | `DbProxy::__construct()` |
| `Larmias\Client\Pool\TcpClientPool` | `TcpClientConnection` | `Larmias\Client\Proxy\TcpClient::__construct()` |

三者的构造函数签名一致，都是 `(ContainerInterface $container, array $options = [], array $config = [])`，`$options` 来自上层组件的 `pool` 配置段：

```php
// config/redis.php
'default' => [
    'host' => '127.0.0.1',
    'port' => 6379,
    'pool' => [
        'min_active' => 1,
        'max_active' => 10,
        'wait_timeout' => 3.0,
        'heartbeat' => 60.0,
        'max_idle_time' => 60.0,
        'max_lifetime' => 0.0,
    ],
],
```

数据库配置里 `mysql` 与 `sqlite` 各有一份 `pool`（模板中分别是 `max_active` 20 与 10）。这些默认值只是建议值，最终仍受运行环境约束：非协程下同样会被改成 1/1。

`DbPool::createConnection()` 会按 `config['type']` 选择连接类：

```php
$type = $this->config['type'] ?? 'mysql';
$class = str_contains($type, '\\') ? $type : match ($type) {
    'mysql' => MysqlConnection::class,
    'sqlite' => SqliteConnection::class,
    default => '',
};
if (!$class || !class_exists($class)) {
    throw new RuntimeException('type class not exists:' . $class);
}
```

所以 `type` 也可以直接写成实现了数据库 `ConnectionInterface` 的类名。

## 上层组件如何取还连接

以 `RedisProxy::__call()` 为例，这是池在生产里最典型的用法——普通命令用完即还，`multi` / `pipeline` / `select` 这类需要固定连接的命令则把连接挂到当前协程上下文，协程结束时 `defer` 归还：

```php
$hasContextConnection = $this->context->has($contextKey);
$connection = $this->getConnection($hasContextConnection);
try {
    return $connection->{$name}(...$arguments);
} finally {
    if (!$hasContextConnection) {
        if ($this->shouldUseSameConnection($name)) {      // multi / pipeline / select
            $this->context->set($contextKey, $connection);
            $handler = function () use ($contextKey, $connection) {
                $this->context->destroy($contextKey);
                $connection->release();
            };
            $this->coroutine ? $this->coroutine->defer($handler) : $handler();
        } else {
            $connection->release();
        }
    }
}
```

这段代码同时说明了两件事：**归还一定要在 `finally` 里**、**需要独占连接时要在同一协程内自行标记并保证只归还一次**。

业务代码通常不需要直接操作 `Pool`，用 Redis / 数据库 / HTTP 客户端提供的代理即可。

## 已知行为与坑（汇总）

| 现象 | 说明与规避 |
|---|---|
| 非协程池耗尽抛 `RuntimeException: Can't shift from an empty datastructure` | `SplQueue` 的 `shift()` 先抛异常，`PoolException` 在该分支不可达；捕获 `RuntimeException`，或先看 `getIdleCount()` |
| 非协程 `wait_timeout` 不生效 | 非协程 `pop()` 不阻塞，立刻失败 |
| `connect()` 返回 `false` 仍算成功 | `Pool` 忽略返回值；连接内部必须抛异常 |
| `close()` 之后还能 `get()` 到新连接 | `get()` 不检查 `closed`；池按一次性对象使用 |
| 重复 `release()` 同一连接 | 同一连接会两次入池，可能被并发复用；严格一次 `get()` 一次 `release()` |
| 归还时不 reset | 脏状态（事务、`select` 切库）由下次 `get()` 的 `reset()` 处理，DB 的 `reset()` 目前是空实现，事务需业务自己回滚 |
| 协程下预热异步 | 构造后立刻读 `getIdleCount()` 可能小于 `min_active` |
| WorkerMan + Fiber 单连接 | `inCoroutine() && !inFiber()` 判定，Fiber 事件循环下退化为单连接 |
| `ping()` 异常打断心跳 | 自定义连接必须自行 try/catch |
| `PoolInterface` 缺监控方法 | 只有 `getConnectionCount()` 等在具体 `Pool` 上 |

## 调优建议

- **`max_active` 按并发量估**：协程数 × 单请求连接占用系数；数据库侧还要低于 `max_connections`，多实例部署时按实例数分摊。
- **`min_active` 用来削峰**：连接建立有握手成本，热点服务保持 1~5 个常驻连接。
- **`heartbeat` 不宜过密**：每次 tick 都要对全部空闲连接 `ping()`，10 个连接 + 1 秒心跳等于每秒 10 次探活。默认 60 秒对大多数场景足够。
- **`max_idle_time` 小于中间件/服务端的空闲断开时间**（如 MySQL `wait_timeout`、负载均衡 350s），否则会拿到被对端单方面关闭的连接；这类连接靠 `isConnected()` 也未必能发现，`ping()` 才是最后一道检查。
- **`max_lifetime` 用于配合服务端滚动重启**：设成比服务端最长重启周期略短，保证连接会被主动换掉。
- **`close_on_destruct` 一般保持 `false`**：池通常与应用同生命周期，析构时机不可控，交给进程退出更安全。
