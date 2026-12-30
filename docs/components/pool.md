# 连接池

`larmias/pool` 提供统一的连接池：协程环境下按需新建、复用到上限、空闲与超龄回收、心跳探活。Redis、数据库、TCP 客户端的连接池都继承自它。

整个包只有三个类：

```text
Pool（abstract）
 ├── 选项与生命周期：initOptions / initialize / close / __destruct
 ├── 取还流程：get / release（幂等）/ getConnection / disConnection
 ├── 运行模式：ensureChannel 首次使用时确定；非协程池进入协程后升级为双通道
 ├── 回收策略：startHeartbeat → checkLifetime / checkMaxIdleTime
 ├── Channel（容量 = max_active）
 │      ├── 协程：引擎 Channel（push 带 1ms 超时、pop 可阻塞等待）
 │      └── 非协程：SplQueue（push 恒成功、pop 不阻塞，空队列返回 null）
 └── Connection（abstract，保存 pool / connectTime / lastActiveTime / inPool / coroutineIo，实现 release/reset/ping）
```

契约都在 `larmias/contracts` 里：`Pool\PoolInterface`、`Pool\ConnectionInterface`、`Pool\PoolException`、`Coroutine\ChannelInterface`、`Coroutine\ChannelFactoryInterface`、`Coroutine\CoroutineInterface`、`TimerInterface`。

## 安装

```bash
composer require larmias/pool
```

`composer.json` 只声明了 `php >= 8.1` 与 `larmias/contracts`，Channel、定时器、协程能力全部来自运行时容器；未绑定协程实现时按同步环境降级，正常使用仍建议通过 Larmias 引擎启动应用。

## 运行环境：容器必须提供的东西

`Pool` 的构造函数会从容器解析：

| 依赖 | 时机 | 说明 |
|---|---|---|
| `CoroutineInterface` | 构造时 | 判断是否处于真异步协程（`isTrueAsync()`）；未绑定时降级为 `false` |
| `TimerInterface` | 开启心跳时按需解析 | 心跳定时器 `tick()` |
| `ChannelFactoryInterface` | 首次 `ensureChannel()` 时（仅协程模式） | 创建容量为 `max_active` 的 Channel |

这些绑定由引擎的 `Worker::bind()`（以及 `Application` 的同步运行时兜底）统一完成——`TimerInterface` / `CoroutineInterface` 指向当前引擎驱动（Swoole、WorkerMan）的实现，`ChannelFactoryInterface` 指向 `Larmias\Coroutine\ChannelFactory`，其底层 Channel 由驱动的 Channel 类提供。

未绑定 `CoroutineInterface` 时 `Pool` 按同步环境降级；协程模式需要 `ChannelFactoryInterface`，开启心跳时需要 `TimerInterface`。请通过引擎启动应用，或在测试里手动向容器绑定假的实现。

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
| `min_active` | int | 首次确定运行模式时预建的连接数；协程环境按配置，同步环境最多预建 1 条；空闲回收也不会让总数低于它 |
| `max_active` | int | 池容量，同时是 Channel 的 size，连接总数上限 |
| `wait_timeout` | float（秒） | 池满时 `pop()` 的等待时间；心跳回收时 `pop()` 也用这个值 |
| `max_idle_time` | float（秒） | 空闲超过该时长的连接会被回收（受 `min_active` 保护） |
| `max_lifetime` | float（秒） | 连接存活上限，`0` 表示不限；判定条件是严格大于 |
| `heartbeat` | float（秒） | 心跳间隔，`<= 0` 关闭心跳；内部换算成毫秒传给 `tick()` |
| `close_on_destruct` | bool | 析构时是否自动 `close()`，默认关闭（池通常活得比对象久） |

选项通过 `array_merge` 覆盖默认值，未传的键保持默认。

## 运行模式：首次使用时确定，可升级为双通道

连接池不再在构造时判断环境并强制单连接。`initOptions()` 只合并默认值，通道与预热推迟到首次实际借用时由 `ensureChannel()` 处理：

- 首次借用发生在协程内：`coroutineMode = true`，创建协程 Channel，并按配置异步预热 `min_active` 条连接。
- 首次借用发生在协程外：`coroutineMode = false`，创建 `SplQueue`，预热 `min(1, min_active)` 条连接，不等待。
- 池先在协程外使用、之后在协程内使用：`switchToCoroutineMode()` 把原同步通道整体挪作 `syncChannel`（只服务协程外借用），协程内改用新建的协程 Channel；已有的阻塞 socket 不会被协程内借出。

判定函数是 `CoroutineInterface::isTrueAsync()`（等价于 `isCoroutine() && ! isFiber()`），同步阶段创建的连接对象会记录 `coroutineIo`，归还在 `syncChannel` 与协程通道之间按创建时机路由：

| 环境 | `isCoroutine()` | `isFiber()` | `isTrueAsync()` / `Pool::isCoroutine()` | 结果 |
|---|---|---|---|---|
| Swoole 协程内 | `true` | 恒 `false` | `true` | 协程通道，可等待、按配置预热 |
| Swoole 主进程/非协程 | `false` | `false` | `false` | 同步通道 `SplQueue` |
| WorkerMan + Fiber 事件循环 | 协程内 `true` | `true` | `false` | 同步通道 `SplQueue`，但 `max_active` 等配置照常生效 |

::: warning 跨上下文借还连接
连接需要在同一运行模式内借用和归还。在协程内借出、却在协程外归还时，连接会被路由回协程 Channel，而 Swoole 的协程 Channel 不能在协程外 `push`，会抛 `Swoole\Error`；反之同步池会从同步通道取连接，不存在该问题。业务代码应保证 `get()` / `release()` 成对出现在同一上下文。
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

1. 解析 `CoroutineInterface`（未绑定时按同步环境降级）；
2. `initOptions()` 合并默认值；
3. `initialize()`：仅启动心跳；通道创建与预热推迟到首次 `get()` 的 `ensureChannel()`。

::: tip 首次使用时才预热
同步环境在首次 `get()` 时同步预热 `min(1, min_active)` 条连接，之前 `getConnectionCount()` / `getIdleCount()` 都是 0。协程环境在首次 `get()` 时异步预热 `min_active` 条，`coroutine->create()` 执行，`get()` 返回时预热可能还没跑完，紧接着读取 `getIdleCount()` / `getConnectionCount()` 可能偏小。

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
ensureChannel() 确定/升级运行模式 → borrowLane() 选通道
Channel 非空 ?
 ├── 是 → pop() 取一个
 │        ├── isConnected() → reset() 后返回
 │        └── 不健康 → disConnection() 并新建一个返回
 └── 否 → connectionCount < max_active ?
          ├── 是 → getConnection() 新建后直接返回（不调用 reset）
          └── 否 → pop(wait_timeout) 等待（仅协程通道可等待）
                   ├── 拿到 → 同上做健康检查
                   └── 超时/空 → 抛 PoolException
```

几个容易忽略的点：

- **`reset()` 只在「从池里取出旧连接」时调用**，新建的连接不会走 `reset()`。
- **`pop()` 回来的连接如果 `isConnected() === false`，会被关闭并立刻新建一个**，调用方无感知。
- 新建连接前先占用 `connectionCount`（`connect()` 在协程内会让出执行权，避免并发借连接突破 `max_active`），失败会回滚计数并关闭半成品；顺序为 `setPool()` → `setCoroutineIo()` → `setLastActiveTime()` → `setConnectTime()` → `connect()`。

池耗尽时的异常：

```php
throw new PoolException('Connection pool exhausted. Cannot establish new connection before wait timeout.');
```

`PoolException` 继承 `RuntimeException`，在 `Larmias\Contracts\Pool` 命名空间下；同步环境与协程超时都抛它。

::: warning 同步通道无法等待
非协程环境使用 `SplQueue`：`get()` 在池满且没有空闲连接时，`Channel::pop()` 直接返回 `null`，`Pool` 立即抛出 `PoolException`（不会真的等 `wait_timeout`）。只有协程 Channel 支持按 `wait_timeout` 阻塞等待。
:::

### `release()` 的行为

```text
laneFor(connection) 选择归还通道（同步通道已存在时按 coroutineIo 分流）
connection.inPool 已为 true ?
 ├── 是 → 直接 return true（重复归还幂等忽略）
 └── 否 → inPool = true → setLastActiveTime(time())
          Channel 已满 ?
           ├── 是 → disConnection()，连接被关闭丢弃（不会放回池）
           └── 否 → push()
                    └── push 失败 → disConnection()
始终 return true
```

注意以下几点：

1. **`release()` 不调用 `reset()`**，重置发生在下一次 `get()`。所以连接的脏状态（未提交事务、`SELECT` 切过的库、`MULTI` 未 `EXEC`）要由连接自己的 `reset()` 负责清理。
2. **`release()` 永远返回 `true`**，即使连接被丢弃。不要用它判断「是否成功归还」。
3. **重复 `release()` 是幂等的**：`Connection::inPool` 标记会在借出（`markBorrowed()`）时复位，`checkLifetime()` / `checkMaxIdleTime()` 直接操作通道不改变标记；已归还/已丢弃的同一连接再次归还时直接忽略，不会重复入池。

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

不满足的放回 Channel。因为只在空闲连接上操作，正在被借用的连接不会被中途关闭。清理逻辑对 `lanes()` 返回的全部通道逐条执行，但不在协程内时会跳过协程通道（协程 Channel 不能在协程外 `pop`）。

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
$pool->getIdleCount();         // 空闲连接数 = 全部通道当前长度之和
$pool->getOptions();           // 生效后的配置
$pool->close();
```

| 方法 | 位置 | 说明 |
|---|---|---|
| `getConnectionCount(): int` | 仅 `Pool` 具体类 | 建连前先占用，自减于 `disConnection()`；建连失败回滚 |
| `getIdleCount(): int` | 仅 `Pool` 具体类 | `lanes()` 中各通道 `length()` 之和 |
| `getOptions(): array` | 仅 `Pool` 具体类 | 合并后的选项（不再改写 `min_active` / `max_active`） |
| `createConnection()` / `get()` / `release()` / `close()` | `PoolInterface` | 接口只声明了这四个 |

用 `PoolInterface` 做类型约束时拿不到前三个方法，需要监控就按 `Pool` 或自定义接口约束。

### `close()` 的语义

```text
已关闭 → 直接 return true（幂等）
标记 closed
删除心跳定时器（heartbeatId > 0 时）
协程：coroutine->create(drain)  非协程：同步 drain
drain：对 lanes() 逐通道处理（不在协程内时协程通道直接 close）→ 循环 pop 直到通道空 → 逐个 disConnection() → Channel::close()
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
| `pop($timeout): ?ConnectionInterface` | 引擎 Channel，可阻塞 `$timeout` 秒 | `SplQueue::shift()`，空队列返回 `null`（不抛异常、不等待） |
| `isEmpty()` / `isFull()` / `length()` | 透传 | `SplQueue` 的 `isEmpty()` / `count() >= size` / `count()` |
| `close()` | 关闭引擎 Channel | 空操作 |
| `isCoroutine(): bool` | `true` | `false`（表示底层是否为协程通道） |

两个实现细节：

- `push()` 用 1ms 超时而不是 `wait_timeout`，所以 `release()` 遇到满池是「快速丢弃」而不是等 3 秒；
- 非协程 `pop()` 没有超时概念，空队列直接返回 `null`，由 `Pool::get()` 转为 `PoolException`。

::: warning `Channel::isCoroutine()` 的含义
它表示该 Channel 实例底层是否为协程 Channel（`$this->channel !== null`），不是查询当前上下文是否处于协程；上下文判定请用 `CoroutineInterface::isTrueAsync()`（等价于 `isCoroutine() && ! isFiber()`）。
:::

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

数据库配置里 `mysql` 与 `sqlite` 各有一份 `pool`（模板中分别是 `max_active` 20 与 10）。这些默认值只是建议值，最终仍受运行模式影响：同步通道无法等待，协程通道按配置预热。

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

以 `RedisProxy::__call()` 为例，这是池在生产里最典型的用法——普通命令用完即还，`multi` / `pipeline` / `select` / `watch` 这类需要固定连接的命令则把连接挂到当前协程上下文，会话收尾（`isSessionClosed()`）或协程退出时归还：

```php
$session = $this->shouldUseSameConnection($name);
if (! $bound) {
    $connection = $this->getConnection();
    $this->borrowedConnections[$connection] = new stdClass(); // 本次借用的 token
    if ($session) {
        $this->context->set($key, $connection);
        $this->coroutine?->defer(function () use ($key, $connection, $token) {
            if (($this->borrowedConnections[$connection] ?? null) !== $token) {
                return; // 已被提前归还
            }
            if ($this->context->get($key) === $connection) {
                $this->context->destroy($key);
            }
            $this->releaseConnection($connection);
        });
    }
}
$result = $this->execute($connection, $name, $arguments);
if (($bound || $session) && $connection->isSessionClosed()) {
    $this->releaseSession($key, $connection, $token);
}
```

这段代码同时说明了几件事：**归还一定要在 `finally` / `defer` 里**、**需要独占连接时要在同一协程内自行标记并保证只归还一次**、**提前归还后要靠 token 让 defer 自动跳过**。池侧 `release()` 另外通过 `Connection::inPool` 幂等地兜底重复归还。

业务代码通常不需要直接操作 `Pool`，用 Redis / 数据库 / HTTP 客户端提供的代理即可。

## 已知行为与坑（汇总）

| 现象 | 说明与规避 |
|---|---|
| 非协程池耗尽抛 `PoolException` | 同步通道空队列 `pop()` 返回 `null`，`Pool` 立即抛 `PoolException`（不等待） |
| 非协程 `wait_timeout` 不生效 | 同步通道 `pop()` 不阻塞，立刻失败；等待只在协程通道生效 |
| `connect()` 返回 `false` 仍算成功 | `Pool` 忽略返回值；连接内部必须抛异常 |
| `close()` 之后还能 `get()` 到新连接 | `get()` 不检查 `closed`；池按一次性对象使用 |
| 跨上下文借还连接 | 协程内借出、协程外归还时会向协程 Channel `push`，Swoole 下抛 `Swoole\Error`；必须在同一运行模式内成对操作 |
| 归还时不 reset | 脏状态（事务、`select` 切库）由下次 `get()` 的 `reset()` 处理，DB 的 `reset()` 目前是空实现，事务需业务自己回滚 |
| 协程下预热异步 | 首次 `get()` 时异步预热 `min_active`，返回后立刻读 `getIdleCount()` 可能偏小；同步环境首次 `get()` 时同步预热最多 1 条 |
| WorkerMan + Fiber | `isFiber()` 为 `true`，`isTrueAsync()` 返回 `false`，按同步通道运行（不可等待），但 `max_active` 等配置照常生效，不再强制改成单连接 |
| `ping()` 异常打断心跳 | 自定义连接必须自行 try/catch |
| `PoolInterface` 缺监控方法 | 只有 `getConnectionCount()` 等在具体 `Pool` 上 |

## 调优建议

- **`max_active` 按并发量估**：协程数 × 单请求连接占用系数；数据库侧还要低于 `max_connections`，多实例部署时按实例数分摊。
- **`min_active` 用来削峰**：连接建立有握手成本，热点服务保持 1~5 个常驻连接。
- **`heartbeat` 不宜过密**：每次 tick 都要对全部空闲连接 `ping()`，10 个连接 + 1 秒心跳等于每秒 10 次探活。默认 60 秒对大多数场景足够。
- **`max_idle_time` 小于中间件/服务端的空闲断开时间**（如 MySQL `wait_timeout`、负载均衡 350s），否则会拿到被对端单方面关闭的连接；这类连接靠 `isConnected()` 也未必能发现，`ping()` 才是最后一道检查。
- **`max_lifetime` 用于配合服务端滚动重启**：设成比服务端最长重启周期略短，保证连接会被主动换掉。
- **`close_on_destruct` 一般保持 `false`**：池通常与应用同生命周期，析构时机不可控，交给进程退出更安全。
