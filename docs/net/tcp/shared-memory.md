# 共享内存服务端

共享内存服务端是一个基于 TCP 的内存存储服务，提供字符串、队列、频道三种数据结构，通过自定义文本协议通信，运行于[运行容器](/core/engine)的 TCP Worker 之上。

## 安装与注册

```bash
composer require larmias/shared-memory
```

`SharedMemoryServiceProvider` 用 `bindIf` 注册四个默认绑定：`CommandExecutorInterface`、`AuthInterface`、`LoggerInterface`、`LockerInterface`，均可覆盖。

## 启动服务器

把 TCP Worker 加入运行容器（见 `tests/SharedMemory/server.php`）：

```php
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\EngineConfig;
use Larmias\Codec\Protocol\FrameProtocol;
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
服务端与客户端都必须使用 `FrameProtocol`（服务端 `OPTION_PROTOCOL`、客户端 `protocol` 配置），否则 TCP 粘包会导致报文解析失败。
:::

常用 Worker 设置：

| 设置 | 说明 |
| --- | --- |
| `auth_password` | 客户端认证密码；未设置时不启用认证 |
| `tick_interval` | 定时任务周期，毫秒，默认 1000 |
| `console_output` | 是否输出控制台日志 |
| `OPTION_PROTOCOL` | 报文协议，固定为 `FrameProtocol` |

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

可通过 `CommandExecutor::addCommand($name, $handler)` 扩展自定义命令。

## 存储结构

业务代码一般通过客户端操作数据。以下为服务端 `Store\*` 类的方法，供命令处理器使用。

### 字符串（Store\Str）

```php
$str = \Larmias\SharedMemory\StoreManager::str();

$str->set('key', 'value');       // bool
$str->get('key');                // mixed
$str->del('key');                // bool
$str->exists('key');             // bool
$str->incr('counter', 1);        // string（返回字符串）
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

// 消费者（id 为 int 连接 ID）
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
$channel->publish(['news']);                    // array：各频道的订阅者 id 列表
$channel->channels($id);                        // array：该 id 的频道列表
$channel->unsubscribeAll($id);                  // bool
```

::: warning publish() 只返回订阅者
`Store\Channel::publish()` 只接收频道参数，返回各频道的订阅者 id 列表；消息内容由命令处理器另行下发给对应连接。
:::
