# 运行容器

运行容器是框架的核心组件，负责管理应用程序的生命周期，包括进程管理、事件循环、信号处理等。

## 基本概念

### 运行容器架构

运行容器由以下核心组件组成：

1. **Kernel（内核）**：管理整个运行容器的生命周期
2. **Worker（工作进程）**：执行具体任务的进程
3. **Driver（驱动）**：底层实现（如 Swoole、Workerman）
4. **Config（配置）**：引擎和工作进程配置

### 工作进程类型

运行容器支持多种工作进程类型：

- **TCP Server**：TCP 服务器
- **UDP Server**：UDP 服务器
- **HTTP Server**：HTTP 服务器
- **WebSocket Server**：WebSocket 服务器
- **Worker Process**：自定义工作进程

### 配置文件

```php
// config/engine.php
return [
    // 支持的驱动：\Larmias\Engine\Swoole\Driver::class
    //             \Larmias\Engine\WorkerMan\Driver::class
    'driver' => \Larmias\Engine\Swoole\Driver::class,
    'workers' => [
        [
            'name' => 'http',
            'type' => \Larmias\Engine\Constants\WorkerType::HTTP_SERVER,
            'host' => '0.0.0.0',
            'port' => 9501,
            'settings' => [
                'worker_num' => 4,
            ],
            'callbacks' => [
                \Larmias\Engine\Constants\Event::ON_REQUEST => [HttpServer::class, 'onRequest'],
            ],
        ],
    ],
    'settings' => [],
    'callbacks' => [],
];
```

## 运行模式

运行模式决定内核如何调度工作进程：是以**多进程**方式常驻运行，还是以**单进程 + 协程**方式运行到任务结束。通过 `settings.mode` 配置，取值为 `Larmias\Engine\Constants` 中的常量。

### 模式常量

| 常量 | 值 | 含义 |
| --- | --- | --- |
| `Constants::MODE_BASE` | `1` | 基础模式，多进程常驻运行 |
| `Constants::MODE_WORKER` | `2` | Worker 模式，单进程协程运行 |

### 调度器映射

驱动的 `Driver::makeScheduler()` 根据运行模式选择调度器：

| 驱动 | MODE_BASE | MODE_WORKER |
| --- | --- | --- |
| Swoole | `WorkerPoolScheduler`（Windows 下退化为 `CoWorkerScheduler`） | `CoWorkerScheduler` |
| Workerman | `WorkerPoolScheduler` | `WorkerScheduler` |

- **WorkerPoolScheduler**：按 `worker_num` 把每个 worker 展开成多个独立进程，由 master 进程统一管理（fork、信号、pid 文件、异常自动拉起）。Workerman 驱动通过该调度器调用 `Worker::runAll()`，走 Workerman 原生多进程模型。
- **CoWorkerScheduler**：用 `Swoole\Coroutine\Scheduler` 在单个进程内为每个 worker 创建一个协程，并开启 `SWOOLE_HOOK_ALL`；每个 worker **只运行一次**，`worker_num` 对其不生效。
- **WorkerScheduler**（Workerman）：在单进程内依次执行各 worker 的 `process()`，通常配合 Fiber 事件循环（如 `Workerman\Events\Fiber`）实现协程调度。

### 行为差异

| 行为 | MODE_BASE | MODE_WORKER |
| --- | --- | --- |
| 进程模型 | 多进程（master + N 个 worker 进程） | 单进程 + 协程，worker 间共享内存 |
| `worker_num` | 生效，按数量展开进程 | 不生效，每个 worker 只执行一次 |
| `reload()` | 支持，平滑重启 worker | 不支持，抛出 `RuntimeException: Cannot support reloading.` |
| `stop()` | 由 master 进程结合 pid 文件发送停止信号并等待 | 停止当前进程的事件循环 / 取消全部协程 |
| 热更新 `hotUpdate` | 支持 | 自动禁用 |
| 退出条件 | worker 常驻，master 等待子进程 | 任务执行完且无运行中的工作时退出 |
| 异常处理 | 打印异常后 kill 父进程，交由 master 决定是否拉起 | 仅打印异常，协程正常结束 |
| 适用场景 | HTTP / TCP / WebSocket 等常驻服务 | 命令行任务、一次性脚本、Windows 环境 |

### 默认值

不同启动入口的默认模式并不相同，需要留意：

- `run()` 辅助函数**强制**使用 `MODE_WORKER`，配置中传入的 `mode` 会被覆盖。
- `Larmias\Engine\Run` 类在未显式指定 `mode` 时默认 `MODE_WORKER`，可以通过 `settings.mode` 改为 `MODE_BASE`（见下方示例）。
- 直接使用 `Kernel` + `EngineConfig`（例如 `config/engine.php` 方式）时，驱动层在 `mode` 缺省的情况下按 `MODE_BASE` 处理。

### 配置示例

基础模式（常驻服务）：

```php
// config/engine.php
return [
    'driver' => \Larmias\Engine\Swoole\Driver::class,
    'settings' => [
        'mode' => \Larmias\Engine\Constants::MODE_BASE,
        'worker_num' => 4,
        'daemonize' => true,
    ],
];
```

Worker 模式（一次性任务，执行完毕自动退出）：

```php
use Larmias\Engine\Constants;
use Larmias\Engine\Run;

$run = new Run($container);
$run->set([
    'driver' => \Larmias\Engine\Swoole\Driver::class,
    'settings' => [
        Constants::OPTION_MODE => Constants::MODE_WORKER,
    ],
]);

$run(function ($worker, $kernel) {
    // 任务逻辑，完成后进程退出
});
```

### 判断当前模式

Swoole 驱动的 Worker 提供 `isInWorkerMode()`，可在回调中判断当前是否处于 Worker 模式：

```php
public function onWorkerStart(): void
{
    if ($this->isInWorkerMode()) {
        // 单进程协程环境，注意不要依赖进程隔离
    }
}
```

::: warning
`MODE_WORKER` 不支持 `reload()` 与热更新，且 worker 之间共享进程内存。构建常驻服务时请优先使用 `MODE_BASE`，并合理规划 `worker_num`。
:::

## 引擎配置

### 配置选项

```php
'settings' => [
    // 运行模式：MODE_BASE（多进程常驻）或 MODE_WORKER（单进程协程），详见「运行模式」
    'mode' => \Larmias\Engine\Constants::MODE_WORKER,

    // 进程所属用户
    'user' => 'www-data',

    // 设置进程所属组
    'group' => 'www-data',

    // 守护进程化
    'daemonize' => false,

    // Worker 进程数
    'worker_num' => 4,

    // pid 文件地址
    'pid_file' => runtime_path('server.pid'),

    // 日志文件地址
    'log_file' => runtime_path('logs/server.log'),

    // stdout 重定向文件地址
    'stdout_file' => runtime_path('logs/stdout.log'),

    // 端口复用
    'reuse_port' => false,

    // 协程 hook 开关
    'enable_coroutine' => true,

    // 最大数据包尺寸
    'package_max_length' => 2097152,

    // 最大发送数据包尺寸
    'send_package_max_length' => 2097152,

    // Listen 队列长度
    'backlog' => 128,

    // 进程循环间隔
    'process_tick_interval' => 200000,

    // 进程安全停止最大等待时间
    'max_wait_time' => 60,

    // 进程停止等待时间
    'stop_wait_time' => 3,

    // 进程异常退出自动恢复
    'worker_auto_recover' => true,

    // log debug
    'log_debug' => false,

    // 是否开启心跳检测
    'open_heartbeat_check' => false,

    // 心跳检测间隔
    'heartbeat_check_interval' => 60,

    // 心跳检测空闲时间
    'heartbeat_idle_time' => 60,

    // 心跳检测是否忽略处理中的连接
    'heartbeat_ignore_processing' => true,
],
```

## 工作进程配置

### 工作进程类型

```php
use Larmias\Engine\Constants\WorkerType;

// TCP 服务器
WorkerType::TCP_SERVER

// UDP 服务器
WorkerType::UDP_SERVER

// HTTP 服务器
WorkerType::HTTP_SERVER

// WebSocket 服务器
WorkerType::WEBSOCKET_SERVER

// 自定义工作进程
WorkerType::WORKER_PROCESS
```

## 内核操作

### 创建内核

```php
use Larmias\Engine\Kernel;

$kernel = Kernel::make($container);
```

### 设置配置

```php
use Larmias\Engine\EngineConfig;

$engineConfig = EngineConfig::build([
    'driver' => \Larmias\Engine\Swoole\Driver::class,
]);

$kernel->setConfig($engineConfig);
```

### 添加工作进程

```php
use Larmias\Engine\WorkerConfig;

$workerConfig = WorkerConfig::build([
    'name' => 'http',
    'type' => WorkerType::HTTP_SERVER,
    'host' => '0.0.0.0',
    'port' => 9501,
]);

$kernel->addWorker($workerConfig);
```

### 运行内核

```php
$kernel->run();
```

### 停止内核

```php
$kernel->stop(true);
```

### 重载内核

```php
$kernel->reload(true);
```

### 获取工作进程

```php
$workers = $kernel->getWorkers();

foreach ($workers as $name => $worker) {
    echo "Worker: {$name}\n";
}
```

### 获取配置

```php
$engineConfig = $kernel->getConfig();
$driver = $kernel->getDriver();
```

## 工作进程操作

### 创建工作进程

```php
namespace App\Workers;

use Larmias\Engine\Worker;

class MyWorker extends Worker
{
    public function onWorkerStart(): void
    {
        echo "Worker started\n";
    }

    public function onWorkerStop(): void
    {
        echo "Worker stopped\n";
    }
}
```

### 注册工作进程

```php
use Larmias\Engine\WorkerConfig;
use Larmias\Engine\Constants\WorkerType;

$workerConfig = WorkerConfig::build([
    'name' => 'my-worker',
    'type' => WorkerType::WORKER_PROCESS,
    'callbacks' => [
        Worker::ON_WORKER_START => [MyWorker::class, 'onWorkerStart'],
        Worker::ON_WORKER_STOP => [MyWorker::class, 'onWorkerStop'],
    ],
]);

$kernel->addWorker($workerConfig);
```

### 获取工作进程信息

```php
public function onWorkerStart(): void
{
    // 获取容器
    $container = $this->getContainer();

    // 获取内核
    $kernel = $this->getKernel();

    // 获取工作进程名称
    $name = $this->getName();

    // 获取工作进程 ID
    $workerId = $this->getWorkerId();

    // 获取引擎配置
    $engineConfig = $this->getEngineConfig();

    // 获取工作进程配置
    $workerConfig = $this->getWorkerConfig();

    // 获取设置
    $settings = $this->getSettings();
}
```

### 初始化方法

```php
namespace App\Workers;

use Larmias\Engine\Worker;

class MyWorker extends Worker
{
    protected function initialize(): void
    {
        // 初始化逻辑
        echo "Worker initialized\n";
    }

    public function onWorkerStart(): void
    {
        echo "Worker started\n";
    }
}
```

## 事件回调

### 全局回调

```php
use Larmias\Engine\EngineConfig;
use Larmias\Engine\Constants\Event;

$engineConfig = EngineConfig::build([
    'callbacks' => [
        Event::ON_WORKER_START => function ($worker) {
            echo "Worker started\n";
        },
        Event::ON_WORKER_STOP => function ($worker) {
            echo "Worker stopped\n";
        },
    ],
]);
```

### 工作进程回调

```php
use Larmias\Engine\WorkerConfig;
use Larmias\Engine\Constants\Event;

$workerConfig = WorkerConfig::build([
    'callbacks' => [
        Event::ON_REQUEST => [HttpServer::class, 'onRequest'],
        Event::ON_MESSAGE => [WebSocketServer::class, 'onMessage'],
        Event::ON_CONNECT => [TcpServer::class, 'onConnect'],
        Event::ON_CLOSE => [TcpServer::class, 'onClose'],
    ],
]);
```

### 回调优先级

```php
$workerConfig = WorkerConfig::build([
    'callbacks' => [
        Event::ON_REQUEST => [
            [Middleware1::class, 'handle'],
            [Middleware2::class, 'handle'],
            [Controller::class, 'handle'],
        ],
    ],
]);
```

## 服务器类型

### HTTP 服务器

```php
use Larmias\Engine\WorkerConfig;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\Constants\Event;

$workerConfig = WorkerConfig::build([
    'name' => 'http',
    'type' => WorkerType::HTTP_SERVER,
    'host' => '0.0.0.0',
    'port' => 9501,
    'settings' => [
        'worker_num' => 4,
        'enable_coroutine' => true,
    ],
    'callbacks' => [
        Event::ON_REQUEST => [HttpServer::class, 'onRequest'],
    ],
]);
```

### TCP 服务器

```php
use Larmias\Engine\WorkerConfig;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\Constants\Event;

$workerConfig = WorkerConfig::build([
    'name' => 'tcp',
    'type' => WorkerType::TCP_SERVER,
    'host' => '0.0.0.0',
    'port' => 9502,
    'settings' => [
        'worker_num' => 2,
        'enable_coroutine' => true,
    ],
    'callbacks' => [
        Event::ON_CONNECT => [TcpServer::class, 'onConnect'],
        Event::ON_RECEIVE => [TcpServer::class, 'onReceive'],
        Event::ON_CLOSE => [TcpServer::class, 'onClose'],
    ],
]);
```

### WebSocket 服务器

```php
use Larmias\Engine\WorkerConfig;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\Constants\Event;

$workerConfig = WorkerConfig::build([
    'name' => 'websocket',
    'type' => WorkerType::WEBSOCKET_SERVER,
    'host' => '0.0.0.0',
    'port' => 9503,
    'settings' => [
        'worker_num' => 2,
        'enable_coroutine' => true,
    ],
    'callbacks' => [
        Event::ON_OPEN => [WebSocketServer::class, 'onOpen'],
        Event::ON_MESSAGE => [WebSocketServer::class, 'onMessage'],
        Event::ON_CLOSE => [WebSocketServer::class, 'onClose'],
    ],
]);
```

### 自定义工作进程

```php
use Larmias\Engine\WorkerConfig;
use Larmias\Engine\Constants\WorkerType;

$workerConfig = WorkerConfig::build([
    'name' => 'worker',
    'type' => WorkerType::WORKER_PROCESS,
    'settings' => [
        'enable_coroutine' => true,
    ],
    'callbacks' => [
        Worker::ON_WORKER_START => [CustomWorker::class, 'onWorkerStart'],
    ],
]);
```

## 实际应用

### HTTP 服务器

```php
namespace App\Servers;

use Larmias\Contracts\Http\OnRequestInterface;
use Larmias\Contracts\Http\RequestInterface;
use Larmias\Contracts\Http\ResponseInterface;

class HttpServer implements OnRequestInterface
{
    public function onRequest(RequestInterface $request, ResponseInterface $response): void
    {
        $response->header('Content-Type', 'text/plain');
        $response->end('Hello, World!');
    }
}
```

### TCP 服务器

```php
namespace App\Servers;

use Larmias\Contracts\Tcp\OnConnectInterface;
use Larmias\Contracts\Tcp\OnReceiveInterface;
use Larmias\Contracts\Tcp\OnCloseInterface;

class TcpServer implements OnConnectInterface, OnReceiveInterface, OnCloseInterface
{
    public function onConnect(int $fd, int $reactorId): void
    {
        echo "Client connected: {$fd}\n";
    }

    public function onReceive(int $fd, int $reactorId, string $data): void
    {
        echo "Received: {$data}\n";
    }

    public function onClose(int $fd, int $reactorId): void
    {
        echo "Client disconnected: {$fd}\n";
    }
}
```

### WebSocket 服务器

```php
namespace App\Servers;

use Larmias\Contracts\WebSocket\OnOpenInterface;
use Larmias\Contracts\WebSocket\OnMessageInterface;
use Larmias\Contracts\WebSocket\OnCloseInterface;

class WebSocketServer implements OnOpenInterface, OnMessageInterface, OnCloseInterface
{
    public function onOpen(int $fd): void
    {
        echo "WebSocket connected: {$fd}\n";
    }

    public function onMessage(int $fd, string $data): void
    {
        echo "Received: {$data}\n";
    }

    public function onClose(int $fd): void
    {
        echo "WebSocket disconnected: {$fd}\n";
    }
}
```

### 自定义工作进程

```php
namespace App\Workers;

use Larmias\Engine\Worker;
use Larmias\Contracts\TimerInterface;

class QueueWorker extends Worker
{
    protected function initialize(): void
    {
        echo "QueueWorker initialized\n";
    }

    public function onWorkerStart(): void
    {
        echo "QueueWorker started\n";

        $timer = $this->container->get(TimerInterface::class);

        $timer->tick(1000, function () {
            $this->processQueue();
        });
    }

    protected function processQueue(): void
    {
        echo "Processing queue...\n";
    }

    public function onWorkerStop(): void
    {
        echo "QueueWorker stopped\n";
    }
}
```
