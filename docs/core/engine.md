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

## 引擎配置

### 配置选项

```php
'settings' => [
    // 运行模式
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
