# 共享内存服务端

共享内存服务端是一个基于 TCP 的内存存储服务，提供字符串、队列、频道三种数据结构，通过自定义文本协议通信，运行于[运行容器](/core/engine)的 TCP Worker 之上。

## 架构组成

- **Server**：服务端主类，提供 `onWorkerStart` / `onConnect` / `onReceive` / `onClose` 四个 Worker 回调；
- **CommandExecutor**：解析命令报文并分派到具体命令类；
- **Auth**：认证管理，检查命令是否允许；
- **StoreManager / Store**：内存存储，`str()` / `queue()` / `channel()` 分别返回 `Store\Str` / `Store\Queue` / `Store\Channel`；
- **ConnectionManager / Context**：连接与上下文管理；
- **Locker**：锁机制，序列化命令执行。

`SharedMemoryServiceProvider` 注册四个默认绑定（`bindIf`）：`CommandExecutorInterface`、`AuthInterface`、`LoggerInterface`、`LockerInterface`。

## 启动服务器

权威写法见 `tests/SharedMemory/server.php`：

```php
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\EngineConfig;
use Larmias\Engine\Kernel;
use Larmias\SharedMemory\Server as SharedMemoryServer;

$kernel = new Kernel($app->getContainer());
$kernel->setConfig(EngineConfig::build([
    'driver' => \Larmias\Engine\WorkerMan\Driver::class,   // 或 Swoole\Driver
    'workers' => [[
        'name' => 'tcp',
        'type' => WorkerType::TCP_SERVER,
        'host' => '0.0.0.0',
        'port' => 2000,
        'settings' => [
            'worker_num' => 1,
            'auth_password' => '123456',                    // 客户端需 auth
            'console_output' => true,
            \Larmias\Engine\Constants::OPTION_PROTOCOL => \Larmias\Codec\Protocol\FrameProtocol::class,
        ],
        'callbacks' => [
            Event::ON_WORKER_START => [SharedMemoryServer::class, 'onWorkerStart'],
            Event::ON_CONNECT     => [SharedMemoryServer::class, 'onConnect'],
            Event::ON_RECEIVE     => [SharedMemoryServer::class, 'onReceive'],
            Event::ON_CLOSE       => [SharedMemoryServer::class, 'onClose'],
        ],
    ]],
]));
$kernel->run();
```

::: warning 必须配置帧协议
服务端与客户端都必须使用 `FrameProtocol`（`OPTION_PROTOCOL` / 客户端 `protocol` 配置），否则 TCP 粘包会导致报文解析失败。
:::

`Server` 构造函数需要六个依赖：`ContainerInterface`、`CommandExecutorInterface`、`AuthInterface`、`TimerInterface`、`ContextInterface`、`LockerInterface`。框架通过容器自动注入，通常不必手动 `new`。

## 请求处理流程

`onReceive()` 的逻辑：

1. `Context::setConnectId($connection->getId())` 绑定当前连接；
2. `CommandExecutor::parse($data)` 解析 JSON 报文为 `Message\Command`；
3. `Auth::check($command)` 校验认证；
4. `Locker::tryLock()` 内执行 `CommandExecutor::execute()`；
5. 把 `Message\Result` 序列化后写回连接。异常经 `handleException()` 转成失败结果返回；认证异常还会关闭连接。

`onWorkerStart()` 用 `tick(tick_interval, 默认 1000ms)` 定时触发各命令对象的 `onTick()`（在锁内执行）。`onClose()` 移除连接、清理上下文数据并触发命令对象的 `onClose()`。

## 命令协议

报文是 JSON：`Command::build($name, $args)` 生成 `{"name":"...","args":[...]}`；`Result` 形如 `{"data":...,"success":true}`。

内置命令名（`Message\Command` 常量）：

| 命令 | 值 | 说明 |
|---|---|---|
| `COMMAND_PING` | `ping` | 心跳 |
| `COMMAND_AUTH` | `auth` | 认证 |
| `COMMAND_SELECT` | `select` | 选择数据库 |
| `COMMAND_STR` | `str` | 字符串操作 |
| `COMMAND_CHANNEL` | `channel` | 频道操作 |
| `COMMAND_QUEUE` | `queue` | 队列操作 |

通过 `CommandExecutor::addCommand($name, $handler)` 可扩展自定义命令。

## 存储结构

以下是服务端 `Store\*` 类的方法（供命令处理器使用，一般业务代码通过客户端操作）。

### 字符串（Store\Str）

```php
$str = \Larmias\SharedMemory\StoreManager::str();

$str->set('key', 'value');       // bool
$str->get('key');                // mixed
$str->del('key');                // bool
$str->exists('key');             // bool
$str->incr('counter', 1);        // string（注意返回字符串）
$str->decr('counter', 1);        // string
$str->clear();                   // bool
$str->count();                   // int
```

### 队列（Store\Queue）

```php
$queue = \Larmias\SharedMemory\StoreManager::queue();

$queue->enqueue('tasks', 'data');        // bool 入队
$queue->dequeue('tasks');                // ?string 出队
$queue->isEmpty('tasks');                // bool
$queue->count('tasks');                  // int

// 消费者（注意 id 是 int 连接 ID）
$queue->addConsumer('tasks', $id);
$queue->delConsumer('tasks', $id);       // id 可空，空则删全部
$queue->hasConsumer('tasks', $id);
$queue->dispatchConsumer('tasks');       // int|false 轮询出一个消费者 id

// 观察者
$queue->addWatch($id, 'tasks');
$queue->hasWatch($id, 'tasks');
$queue->unWatch($id);
```

### 频道（Store\Channel）

```php
$channel = \Larmias\SharedMemory\StoreManager::channel();

$channel->subscribe(['news', 'updates'], $id);  // array：该 id 订阅的频道
$channel->unsubscribe(['news'], $id);           // array：剩余频道
$channel->publish(['news']);                    // array：[['id' => [...订阅者id], 'channel' => 'news'], ...]
$channel->channels($id);                        // array：该 id 的频道列表
$channel->unsubscribeAll($id);                  // bool
```

::: warning `publish()` 只返回订阅者
`Store\Channel::publish()` 只接收频道参数，返回各频道的订阅者 id 列表，**消息内容由调用方（命令处理器）另行下发给这些连接**。文档旧版写的 `publish(['news'], 'message')` 传第二个参数是错误的。
:::

## 锁与日志

`Locker::tryLock(Closure $fn)` 包裹命令执行，Serializes 并发访问。`Logger::trace(string $message, string $level)` 记录日志，服务端在连接/断开/收命令时都会打点。
