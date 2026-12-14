# 共享内存服务端

共享内存服务端是一个基于 TCP 的内存存储服务，提供字符串、队列、频道三种数据结构，通过自定义文本协议通信，运行于[运行容器](/core/engine)的 TCP Worker 之上。

## 安装与注册

```bash
composer require larmias/shared-memory
```

`SharedMemoryServiceProvider` 用 `bindIf` 注册四个默认绑定：`CommandExecutorInterface`、`AuthInterface`、`LoggerInterface`、`LockerInterface`，均可覆盖。

## 启动服务器

把 TCP Worker 加入运行容器（见 `tests/SharedMemory/server.php`）：

::: tip 独立启动脚本
`SharedMemory\Server` 由容器解析，依赖 `SharedMemoryServiceProvider` 与协程 `LockerInterface` 的绑定。用 `Larmias\Framework\run()` 启动时框架已完成初始化；如果自己写启动脚本（`Kernel` + `EngineConfig`），需要在取容器前调用 `$app->initialize()`，否则会解析失败。
:::

```php
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\EngineConfig;
use Larmias\Codec\Protocol\FrameProtocol;
use Larmias\Engine\Kernel;
use Larmias\SharedMemory\Server as SharedMemoryServer;

$kernel = new Kernel($app->getContainer());
$kernel->setConfig(EngineConfig::build([
    'driver' => \Larmias\Engine\Swoole\Driver::class,   // 或 WorkerMan\Driver（协议类不同，见下方说明）    'workers' => [[
        'name' => 'tcp',
        'type' => WorkerType::TCP_SERVER,
        'host' => '0.0.0.0',
        'port' => 2000,
        'settings' => [
            'worker_num' => 1,
            'auth_password' => '123456',                    // 设置后客户端需先 auth
            'console_output' => true,
            \Larmias\Engine\Constants::OPTION_PROTOCOL => FrameProtocol::class,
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
服务端与客户端都必须使用相同的帧协议（服务端 `OPTION_PROTOCOL`、客户端 `protocol` 配置），否则 TCP 粘包会导致报文解析失败。

Swoole 驱动使用 `Larmias\Codec\Protocol\FrameProtocol`；WorkerMan 驱动同样可以直接使用 `FrameProtocol`（引擎会自动适配为 WorkerMan 静态协议），也可以改用 `\Workerman\Protocols\Frame::class`。两者帧格式一致，客户端统一使用 `FrameProtocol`。
:::

::: warning 必须单 worker 运行
`worker_num` 必须为 `1`。字符串、队列、频道的数据保存在 worker 进程内，多进程之间不会共享，服务端启动时会直接拒绝 `worker_num > 1` 的配置。
:::

常用 Worker 设置：

| 设置 | 说明 |
| --- | --- |
| `auth_password` | 客户端认证密码；未设置时不启用认证 |
| `tick_interval` | 定时任务周期，毫秒，默认 1000 |
| `worker_num` | 必须为 1 |
| `console_output` | 是否输出控制台日志 |
| `max_package_size` | 单包最大字节数，0 表示不限制；建议按业务设置 |
| `persist_file` | 可选，快照文件路径；设置后在 `onWorkerStop` 中落盘、启动时恢复 |
| `persist_interval` | 可选，周期快照间隔（秒），0 表示只在停机时落盘 |
| `OPTION_PROTOCOL` | 报文协议，Swoole 用 `FrameProtocol`，WorkerMan 可用 `FrameProtocol` 或 `\Workerman\Protocols\Frame` |

### 持久化与停机

设置 `persist_file` 并把 `Event::ON_WORKER_STOP => [SharedMemoryServer::class, 'onWorkerStop']` 加入 Worker 回调后：

- 启动时自动加载快照（`unserialize` 本地文件，只应指向可信路径）；
- 停机前把所有“已投递未确认”的队列消息重新入队，再写快照，避免消息丢失；
- 快照包含所有已创建且可序列化的存储（`str`、`queue`、`channel` 以及 task 等组件存储）；单个存储不可序列化时会被跳过并记录警告。

## 认证

设置 `auth_password` 后，客户端须先发送 `auth` 命令并传入正确密码；认证通过后该连接才可执行其他命令。`ping` 与 `auth` 命令始终免认证。认证失败时服务端返回失败结果并关闭连接。

## 命令协议

报文为 JSON。命令格式：`Command::build($name, $args)` 生成 `{"name":"...","args":[...]}`；结果格式：`Result::build($data, $success)` 生成 `{"data":...,"success":true}`。

内置命令（`Message\Command` 常量）：

| 命令 | 值 | 说明 |
| --- | --- | --- |
| `COMMAND_PING` | `ping` | 心跳 |
| `COMMAND_AUTH` | `auth` | 认证 |
| `COMMAND_SELECT` | `select` | 选择数据库，参数为库名，默认 `default` |
| `COMMAND_STR` | `str` | 字符串操作 |
| `COMMAND_CHANNEL` | `channel` | 频道操作 |
| `COMMAND_QUEUE` | `queue` | 队列操作 |

可通过 `CommandExecutor::addCommand($name, $handler)` 扩展自定义命令。自定义命令类必须声明 `protected array $actions = ['action1', 'action2']` 列出允许远程调用的动作；`handle` 始终允许，未声明的动作（包括 `Command` 基类方法）会被拒绝。

`select` 的库名只允许字母、数字、`_`、`-`，长度不超过 64，存储空间总数上限 256。

## 存储结构

业务代码一般通过客户端操作数据。以下为服务端 `Store\*` 类的方法，供命令处理器使用。

为避免内存无限增长，内置上限：字符串最多 100000 个键；队列最多 10000 个、单队列最多 100000 条；频道最多 10000 个。超限时命令返回失败结果。

### 字符串（Store\Str）

```php
$str = \Larmias\SharedMemory\StoreManager::str();

$str->set('key', 'value');        // bool（会清除已有 TTL）
$str->setex('key', 'value', 60);  // bool 设置值并指定 TTL（秒）
$str->expire('key', 60);          // bool 设置已有键的 TTL，ttl <= 0 删除键
$str->ttl('key');                 // int：-2 不存在，-1 无过期时间，其余为剩余秒数
$str->get('key');                 // mixed
$str->del('key');                 // bool
$str->exists('key');              // bool
$str->incr('counter', 1);         // string（保留已有 TTL）
$str->decr('counter', 1);         // string
$str->clear();                    // bool
$str->count();                    // int
```

过期键采用惰性清理：在 `get/exists/ttl/incr/del` 访问、`count` 统计以及写入容量检查时移除。

### 队列（Store\Queue）

```php
$queue = \Larmias\SharedMemory\StoreManager::queue();

$queue->enqueue('tasks', 'data');        // bool 入队
$queue->dequeue('tasks');                // ?string 出队
$queue->isEmpty('tasks');                // bool
$queue->count('tasks');                  // int

// 消费者（id 为 int 连接 ID）
$queue->addConsumer('tasks', $id);
$queue->delConsumer('tasks', $id);       // id 可空，空则删全部
$queue->hasConsumer('tasks', $id);
$queue->dispatchConsumer('tasks');       // int|false 轮询出一个消费者 id

// 观察者
$queue->addWatch($id, 'tasks');
$queue->hasWatch($id, 'tasks');
$queue->unWatch($id);

// TTL
$queue->expire('tasks', 60);             // bool：整个队列 60 秒后过期
$queue->ttl('tasks');                    // int：-2 不存在 / -1 无过期 / 剩余秒数
$queue->purgeExpired();                  // void

// 投递确认与重试
$token = $queue->addInFlight('tasks', 'data');  // string 投递 token
$queue->ack($token);                     // bool 确认消费
$queue->nack($token);                     // ?string 拒绝并重新入队，返回队列名
$queue->recoverExpired();                 // array 重投超时未确认消息，返回队列名列表
$queue->requeueAllInFlight();             // array 停机前把所有投递中消息重新入队
$queue->addAttempt('tasks', 'data');      // int 记录投递尝试次数
$queue->fail('tasks', 'data');            // void 进入死信
$queue->failed('tasks');                  // array 死信列表
$queue->clearFailed('tasks');             // bool 清空死信
```

投递中的消息默认 60 秒未确认会重投，累计超过 `QueueInterface::MAX_ATTEMPTS`（3 次）后进入死信列表；重投与清理由 `tick_interval` 驱动，无需客户端额外处理。

### 频道（Store\Channel）

```php
$channel = \Larmias\SharedMemory\StoreManager::channel();

$channel->subscribe(['news', 'updates'], $id);  // array：该 id 订阅的频道
$channel->unsubscribe(['news'], $id);           // array：剩余频道
$channel->publish(['news']);                    // array：各频道的订阅者 id 列表
$channel->channels($id);                        // array：该 id 的频道列表
$channel->unsubscribeAll($id);                  // bool
$channel->expire('news', 60);                   // bool：频道 60 秒后过期
$channel->ttl('news');                          // int：-2 不存在 / -1 无过期 / 剩余秒数
$channel->purgeExpired();                       // void
```

::: warning publish() 只返回订阅者
`Store\Channel::publish()` 只接收频道参数，返回各频道的订阅者 id 列表；消息内容由命令处理器另行下发给对应连接。
:::
