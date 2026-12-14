# 运行容器

运行容器（Engine）是框架的核心组件，负责管理应用程序的整个生命周期：读取引擎配置、选择驱动、创建并调度 worker、绑定运行时契约、分发事件回调，以及处理停止与平滑重载。HTTP / TCP / UDP / WebSocket 服务与常驻任务都运行在它之上。

## 安装与驱动

```bash
composer require larmias/engine
# 按实际环境二选一
composer require larmias/engine-swoole   # 需要 ext-swoole >= 4.8
composer require larmias/engine-workerman # 需要 workerman/workerman ^4.1
```

| 驱动 | 类 | 调度器 |
| --- | --- | --- |
| Swoole | `Larmias\Engine\Swoole\Driver` | `WorkerPoolScheduler` / `CoWorkerScheduler` |
| Workerman | `Larmias\Engine\WorkerMan\Driver` | `WorkerPoolScheduler` / `WorkerScheduler` |

::: tip 命名空间大小写
Workerman 驱动的命名空间是 `Larmias\Engine\WorkerMan`（`WorkerMan` 中 M 大写），与 Composer 包名 `larmias/engine-workerman` 不同。
:::

`EngineServiceProvider` 会注册 `engine.php` 配置的发布；执行 `php bin/larmias vendor:publish` 后可在 `config/engine.php` 中修改默认配置。

## 核心概念

| 组件 | 职责 |
| --- | --- |
| `Kernel`（内核） | 持有 `EngineConfig` 与 `Driver`，创建 worker，控制 `run()` / `stop()` / `reload()` |
| `EngineConfig` | 描述 `driver`、`workers`、`settings`、`callbacks`；`build()` 时把数组转换为 `WorkerConfig` |
| `WorkerConfig` | 单个 worker 的名称、类型、地址、端口、独立 `settings` 与 `callbacks` |
| `Driver` | 按模式创建调度器，并提供 server / process / eventLoop / timer / signal / context / coroutine / channel 的实现类 |
| `Scheduler` | 决定 worker 是以多进程常驻还是单进程协程方式运行 |
| `Worker` | 实际运行单元；启动时绑定运行时接口、重置随机种子与 OPcache、触发生命周期回调 |

### 生命周期

```text
config/engine.php
  └─ EngineConfig::build()  →  Kernel::setConfig()  →  setDriver()
       └─ Kernel::run()
            ├─ initWorkers()：按 settings.enabled 过滤并实例化 worker
            ├─ BeforeStartCallback：设置主进程标题、派发 BeforeStart 事件
            └─ Driver::run()
                 └─ Scheduler::start()
                      └─ workerStart() → ON_WORKER_START → process() → workerStop() → ON_WORKER_STOP
```

要点：

- `EngineConfig::build()` 未配置 `driver` 会抛出 `RuntimeException: Engine driver not set`。
- `Kernel::addWorker()` 遇到 `settings.enabled === false` 的 worker 会直接跳过；不支持的 `WorkerType` 抛出 `RuntimeException: not support: ...`。
- 未配置 `name` 时，`Kernel` 会生成 12 位随机字符串作为 worker 名称。
- `Worker::run()` 在触发事件前会调用 `reset()`（重置随机种子，清理 apc / OPcache）与 `bind()`（绑定驱动提供的运行时接口）。

### 配置来源

框架应用中，`Application::getEngineConfig('engine')` 会在 `config/engine.php` 基础上自动追加：

- 通过注解/服务发现注册的 server 与 process：生成对应 `workers` 条目，默认 `worker_num = CPU 核数`、`enabled = true`、`host = 0.0.0.0`、`port = 9501`；
- 通过 `EventBuilder::fromClass()` 根据类实现的接口自动生成 `callbacks`；
- `config/process.php` 中声明的常驻进程；
- 字符串形式的 `{key}` 占位符会用引擎 `settings` 或环境变量替换。

手动方式则直接用 `Kernel` + `EngineConfig::build()`，或通过 `Run` / `run()` 辅助函数启动，详见后文。

## 引擎配置

### 基础配置

```php
// config/engine.php
use Larmias\Engine\Constants;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Constants\WorkerType;

return [
    // 驱动类：Swoole 或 Workerman
    'driver' => \Larmias\Engine\Swoole\Driver::class,

    'workers' => [
        [
            'name' => 'http',
            'type' => WorkerType::HTTP_SERVER,
            'host' => '0.0.0.0',
            'port' => 9501,
            'settings' => [
                'worker_num' => 4,
            ],
            'callbacks' => [
                Event::ON_REQUEST => [\App\Servers\HttpServer::class, 'onRequest'],
            ],
        ],
    ],

    // 全局 settings，对内核和所有 worker 生效
    'settings' => [
        Constants::OPTION_MODE => Constants::MODE_BASE,
        Constants::OPTION_WORKER_NUM => 4,
        Constants::OPTION_DAEMONIZE => false,
        Constants::OPTION_PID_FILE => runtime_path('server.pid'),
        Constants::OPTION_LOG_FILE => runtime_path('logs/server.log'),
    ],

    // 全局 callbacks，会合并进每个 worker 的回调表
    'callbacks' => [
        Event::ON_WORKER_START => function ($worker) {
            echo "Worker #{$worker->getWorkerId()} started\n";
        },
    ],
];
```

`WorkerConfig::build()` 也支持链式设置：

```php
use Larmias\Engine\WorkerConfig;
use Larmias\Engine\Constants\WorkerType;

$workerConfig = WorkerConfig::build()
    ->setName('http')
    ->setType(WorkerType::HTTP_SERVER)
    ->setHost('0.0.0.0')
    ->setPort(9501)
    ->setSettings(['worker_num' => 4])
    ->setCallbacks($callbacks);
```

### 全局设置项

驱动通过 `Constants::OPTION_*` 读取以下键；`swoole_` 前缀的键会原样透传给 Swoole Server 的 `set()`。

| 键 | 常量 | 默认值 | 说明 |
| --- | --- | --- | --- |
| `mode` | `OPTION_MODE` | `MODE_BASE`（驱动层） | 运行模式，见「运行模式」 |
| `user` / `group` | `OPTION_USER` / `OPTION_GROUP` | `null` | 进程所属用户/组（Workerman 映射到 `Worker::$user` / `$group`） |
| `transport` / `protocol` | `OPTION_TRANSPORT` / `OPTION_PROTOCOL` | `null` | Workerman 传输层 / 应用层协议 |
| `daemonize` | `OPTION_DAEMONIZE` | `false` | 守护进程化 |
| `worker_num` | `OPTION_WORKER_NUM` | `1` | 每个 worker 展开的进程数，`MODE_WORKER` 下不生效 |
| `pid_file` / `log_file` / `stdout_file` | `OPTION_PID_FILE` 等 | `null` | pid 文件、日志、stdout 重定向；框架 `run()` 会自动填充 runtime 路径 |
| `reuse_port` | `OPTION_REUSE_PORT` | `false`（Swoole `worker_num>1` 时自动开启） | 端口复用（Swoole `enable_reuse_port` / Workerman `reusePort`） |
| `raw_context` | `OPTION_RAW_CONTEXT` | `[]` | Workerman socket context |
| `enable_coroutine` | `OPTION_ENABLE_COROUTINE` | `true` | Swoole 子进程协程开关；Swoole 的服务器类 worker（HTTP/TCP/WebSocket/UDP）必须为 `true`，`false` 仅适用于 `WORKER_PROCESS`。Workerman 驱动没有独立开关，上下文隔离取决于 `event_loop_class` |
| `package_max_length` | `OPTION_PACKAGE_MAX_LENGTH` | `null` | 最大包长（Swoole 透传 `package_max_length`；协议层校验同时接受 `max_package_size` 作为覆盖值，Workerman 映射到 `TcpConnection::$defaultMaxPackageSize`） |
| `send_package_max_length` | `OPTION_SEND_PACKAGE_MAX_LENGTH` | `null` | 最大发送缓冲（Workerman `TcpConnection::$defaultMaxSendBufferSize`） |
| `backlog` | `OPTION_BACKLOG` | `null` | 监听队列长度（Workerman socket context） |
| `event_loop_class` | `OPTION_EVENT_LOOP_CLASS` | `null` | Workerman 事件循环类，如 `Workerman\Events\Fiber::class`。默认由 Workerman 选择 `Select`/`Event`；使用 `Fiber` 时每个回调拥有独立 Fiber 上下文（需额外安装 `revolt/event-loop`） |
| `process_tick_interval` | `OPTION_PROCESS_TICK_INTERVAL` | `1` | 毫秒；`ON_WORKER_HANDLE` 轮询与 `wait()` 的间隔 |
| `name` / `process_title` / `process_title_dot` / `app_name` | `OPTION_PROCESS_NAME` 等 | `''` / 回调 / `'.'` / 启动文件名 | 进程标题，由 `BaseCallback::setProcessTitle()` 使用 |
| `logger` | — | `true` | 是否输出启动/停止日志 |
| `max_wait_time` | `OPTION_MAX_WAIT_TIME` | `3` | Swoole master 等待 worker 退出的超时（秒） |
| `stop_wait_time` | `OPTION_STOP_WAIT_TIME` | `3` | Swoole 轮询等待 master 退出的超时（秒） |
| `worker_auto_recover` | `OPTION_WORKER_AUTO_RECOVER` | `true` | worker 异常退出后是否自动拉起 |
| `log_debug` | `OPTION_LOG_DEBUG` | `false` | 打印 master 进程调试日志 |
| `open_heartbeat_check` | `OPTION_OPEN_HEARTBEAT_CHECK` | `false` | 是否开启连接心跳检测 |
| `heartbeat_check_interval` | `HEARTBEAT_CHECK_INTERVAL` | `60` | 心跳检测间隔（秒） |
| `heartbeat_idle_time` | `HEARTBEAT_IDLE_TIME` | `2 × 间隔` | 空闲判定时间（秒） |
| `heartbeat_ignore_processing` | `HEARTBEAT_IGNORE_PROCESSING` | `true` | 忽略正在处理中的连接 |
| `hotUpdate` | — | 未启用 | worker 级热更新配置，见「停止、重载与热更新」 |

::: warning 同名设置的优先级
`Worker::getSettings()` 内部执行 `array_merge(worker.settings, engine.settings)`，因此**同名键以引擎全局 `settings` 为准**。若希望某个 worker 使用不同的 `worker_num`，不要在全局 `settings` 中设置该键。
:::

### 工作进程配置

| 字段 | 类型 | 默认值 | 说明 |
| --- | --- | --- | --- |
| `name` | `string` | `''`（内核生成随机名） | worker 名称，用于进程标题与索引 |
| `type` | `int` | `WorkerType::TCP_SERVER` | 工作进程类型 |
| `host` / `port` | `?string` / `?int` | `null` | 监听地址与端口；`port` 允许 `1~65535`，非法值抛 `InvalidArgumentException` |
| `settings` | `array` | `[]` | worker 级设置，可包含 `enabled`、`hotUpdate` 等 |
| `callbacks` | `array` | `[]` | 事件回调表 |

## 运行模式

运行模式决定调度器如何启动 worker：多进程常驻，还是单进程 + 协程执行到任务结束。通过 `settings.mode` 配置，取值为 `Larmias\Engine\Constants` 中的常量。

### 模式常量与调度器映射

| 常量 | 值 | 含义 |
| --- | --- | --- |
| `Constants::MODE_BASE` | `1` | 基础模式，多进程常驻运行 |
| `Constants::MODE_WORKER` | `2` | Worker 模式，单进程协程运行 |

| 驱动 | MODE_BASE | MODE_WORKER |
| --- | --- | --- |
| Swoole | `WorkerPoolScheduler`（Windows 下退化为 `CoWorkerScheduler`） | `CoWorkerScheduler` |
| Workerman | `WorkerPoolScheduler` | `WorkerScheduler` |

- **WorkerPoolScheduler**：按 `worker_num` 把每个 worker 展开成多个子进程，由 master 进程统一管理（fork、信号、pid 文件、异常拉起）。Workerman 驱动通过该调度器调用 `Worker::runAll()`，走原生多进程模型。
- **CoWorkerScheduler**：用 `Swoole\Coroutine\Scheduler` 在单进程内为每个 worker 创建一个协程（默认 `SWOOLE_HOOK_ALL`）；每个 worker 仅执行一次，`worker_num` 不生效。可通过 `swoole_hook_flags` 覆盖 hook 标志。
- **WorkerScheduler**（Workerman）：在单进程内依次执行 worker 的 `process()`。由于 `process()` 会阻塞事件循环，该模式**只支持单个 `WORKER_PROCESS` 类型的 worker**；worker 数量大于 1 或类型为 HTTP/TCP/UDP/WebSocket 时会在启动阶段抛出 `RuntimeException`。

### 行为差异

| 行为 | MODE_BASE | MODE_WORKER |
| --- | --- | --- |
| 进程模型 | 多进程（master + N 个 worker 进程） | 单进程 + 协程，worker 间共享内存 |
| `worker_num` | 生效，按数量展开进程 | 不生效，每个 worker 只执行一次 |
| `reload()` | 支持，平滑重启 worker | 不支持，抛出 `RuntimeException: Cannot support reloading.` |
| `stop()` | Swoole 通过 pid 文件向 master 发信号并等待；重复停止信号会升级为强制终止；Workerman 通过 `Worker::command()` | 停止事件循环 / 取消全部协程（Swoole），或停止 Workerman 全局事件循环；跨进程调用会抛出 `RuntimeException` |
| 热更新 `hotUpdate` | 支持 | 自动禁用 |
| 退出条件 | worker 常驻，master 等待子进程 | 协程执行完毕且无运行中工作（含用户定时器）时退出 |
| 异常处理 | Swoole 的 worker 启动失败以专用退出码退出，master 不再自动拉起；运行期异常打印后以非零码退出，由 `worker_auto_recover` 决定是否拉起；Workerman 调用 `Worker::stopAll()` | 协程内异常被捕获并打印，不中断调度器 |
| 适用场景 | HTTP / TCP / WebSocket 等常驻服务 | 命令行任务、一次性脚本、Windows 环境 |

### 默认模式

不同启动入口的默认模式并不相同：

- `Larmias\Framework\run()`：**强制**把 `settings.mode` 写为 `MODE_WORKER`，传入的 `mode` 会被覆盖；同时自动合并 `Application::getEngineConfig()` 并填充 `pid_file` / `log_file`。
- `Larmias\Engine\run()` 与 `Larmias\Engine\Run`：仅在未显式设置 `settings.mode` 时补上 `MODE_WORKER`，传入的 `mode` 会被保留。
- 直接使用 `Kernel` + `EngineConfig`（例如 `config/engine.php` + Worker 命令）时，驱动层在 `mode` 缺省的情况下按 `MODE_BASE` 处理。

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

Worker 模式（一次性任务，执行完自动退出）：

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

`run()` 辅助函数会创建一个名为 `MainProcess` 的 `WORKER_PROCESS`，并把回调注册到 `Event::ON_WORKER_START`：

```php
use function Larmias\Engine\run;

run(function ($worker, $kernel) {
    // 一次性任务
}, ['driver' => \Larmias\Engine\Swoole\Driver::class]);
```

### 判断当前模式

Swoole 驱动的 Worker 提供 `isInWorkerMode()`，可在回调中判断当前是否处于 Worker 模式：

```php
use Larmias\Engine\Constants\Event;

$callbacks = [
    Event::ON_WORKER_START => function ($worker) {
        if ($worker->isInWorkerMode()) {
            // 单进程协程环境，注意不要依赖进程隔离
        }
    },
];
```

::: warning
`MODE_WORKER` 不支持 `reload()` 与热更新，且 worker 之间共享进程内存。构建常驻服务时请优先使用 `MODE_BASE`，并合理规划 `worker_num`。
:::

## 内核 API

```php
use Larmias\Engine\EngineConfig;
use Larmias\Engine\Kernel;
use Larmias\Engine\WorkerConfig;
use Larmias\Engine\Constants\WorkerType;

$kernel = Kernel::make($container);

$engineConfig = EngineConfig::build([
    'driver' => \Larmias\Engine\Swoole\Driver::class,
    'settings' => ['worker_num' => 4],
]);
$kernel->setConfig($engineConfig); // 内部会调用 setDriver()

$kernel->addWorker(WorkerConfig::build([
    'name' => 'http',
    'type' => WorkerType::HTTP_SERVER,
    'host' => '0.0.0.0',
    'port' => 9501,
]));

$kernel->run();        // 启动，返回 0
$kernel->stop(true);   // 停止；$force 语义由驱动决定
$kernel->reload(true); // 重载；MODE_WORKER 下抛异常
```

| 方法 | 说明 |
| --- | --- |
| `Kernel::make(ContainerInterface $container): static` | 创建内核 |
| `setConfig(EngineConfigInterface $config): self` | 设置引擎配置并初始化驱动 |
| `setDriver(DriverInterface|string $driver, ?array $settings = null): self` | 字符串类名通过容器解析；同时把 `settings` 写入驱动 |
| `addWorker(WorkerConfigInterface $config): KernelInterface` | 添加 worker，`enabled = false` 时跳过 |
| `initWorkers(): void` | 把 `EngineConfig::getWorkers()` 批量加入内核 |
| `run(): int` | 启动调度器 |
| `stop(bool $force = true): void` / `reload(bool $force = true): void` | 转发给驱动 |
| `getWorkers()` / `getConfig()` / `getDriver()` | 读取当前 worker 表、配置与驱动实例 |

## 事件与回调

### 事件常量

回调键统一使用 `Larmias\Engine\Constants\Event`；`Worker::ON_WORKER_START` / `ON_WORKER_STOP`（值为 `onWorkerStart` / `onWorkerStop`）是 Worker 内部触发键，普通业务回调请使用 `Event` 常量。

| 事件 | 值 | 回调参数 | 对应接口 |
| --- | --- | --- | --- |
| `Event::ON_WORKER_START` | `workerStart` | `WorkerInterface $worker` | `Contracts\Worker\OnWorkerStartInterface` |
| `Event::ON_WORKER_HANDLE` | `workerHandle` | `WorkerInterface $worker` | `Contracts\Worker\OnWorkerHandleInterface` |
| `Event::ON_WORKER_SIGNAL` | `workerSignal` | `int $signalNo` | — |
| `Event::ON_WORKER_STOP` | `workerStop` | `WorkerInterface $worker` | `Contracts\Worker\OnWorkerStopInterface` |
| `Event::ON_CONNECT` | `connect` | `Tcp\ConnectionInterface $connection` | `Tcp\OnConnectInterface` |
| `Event::ON_RECEIVE` | `receive` | `Tcp\ConnectionInterface $connection, mixed $data` | `Tcp\OnReceiveInterface` |
| `Event::ON_PACKET` | `packet` | `Udp\ConnectionInterface $connection, mixed $data` | `Udp\OnPacketInterface` |
| `Event::ON_REQUEST` | `request` | `Http\RequestInterface $request, Http\ResponseInterface $response` | `Http\OnRequestInterface` |
| `Event::ON_OPEN` | `open` | `WebSocket\ConnectionInterface $connection` | `WebSocket\OnOpenInterface` |
| `Event::ON_MESSAGE` | `message` | `WebSocket\ConnectionInterface $connection, WebSocket\FrameInterface $frame` | `WebSocket\OnMessageInterface` |
| `Event::ON_CLOSE` | `close` | `ConnectionInterface $connection` | `Tcp\OnCloseInterface` / `WebSocket\OnCloseInterface` |

`ON_WORKER_HANDLE` 由 `WORKER_PROCESS` 类型按 `process_tick_interval` 周期触发；`ON_WORKER_SIGNAL` 由 Swoole master 在收到信号后转发给对应 worker。

### PSR 事件

内核在生命周期中还会派发以下 PSR-14 事件（位于 `Larmias\Engine\Events`）：

| 事件 | 携带数据 | 派发时机 |
| --- | --- | --- |
| `BeforeStart` | `KernelInterface $kernel` | `Kernel::run()` 中，driver 启动前 |
| `WorkerStart` | `int $workerId` | `ON_WORKER_START` 回调之前 |
| `AfterWorkerStart` | `int $workerId` | `ON_WORKER_START` 回调之后 |
| `WorkerStop` | `int $workerId` | `ON_WORKER_STOP` 回调之前 |

可在 `config/listeners.php` 或注解中注册监听器。

### 回调合并与优先级

`Worker::registerEventCallback()` 按 **引擎全局 `callbacks` → worker `callbacks` → 内置启动/停止回调** 的顺序合并：

```php
use Larmias\Engine\Constants\Event;

$workerConfig = WorkerConfig::build([
    'callbacks' => [
        // 回调队列：按数组顺序依次执行
        Event::ON_REQUEST => [
            [Middleware1::class, 'handle'],
            [Middleware2::class, 'handle'],
            [Controller::class, 'handle'],
        ],
    ],
]);
```

- 值是 `[类名, 方法名]` 且不是可调用闭包时，`Worker::trigger()` 会通过容器解析类实例后调用；
- 同名事件若写成二维数组的「队列」会追加，单个回调会覆盖之前的单个回调；
- 内置的 `WorkerStartCallback` / `WorkerStopCallback` 负责进程标题、日志、PSR 事件分发，最后才触发用户的 `Event::ON_WORKER_START` / `ON_WORKER_STOP` 回调。

### 自动绑定回调

`EventBuilder::fromClass()` 会扫描类实现的接口，自动生成事件回调表；框架发现 server / process 时正是用它注册回调：

```php
use Larmias\Engine\Support\EventBuilder;
use Larmias\Engine\Constants\Event;

$callbacks = EventBuilder::fromClass(HttpServer::class)
    ->on(Event::ON_WORKER_START, function ($worker) {
        // 追加自定义回调
    })
    ->build();
```

## 工作进程类型

```php
use Larmias\Engine\Constants\WorkerType;

WorkerType::TCP_SERVER;        // 1，TCP 服务器
WorkerType::UDP_SERVER;        // 2，UDP 服务器
WorkerType::HTTP_SERVER;       // 3，HTTP 服务器
WorkerType::WEBSOCKET_SERVER;  // 4，WebSocket 服务器
WorkerType::WORKER_PROCESS;    // 5，自定义工作进程
```

`WorkerType::getText(int $type)` 返回可读名称（`Tcp Server` 等），未知类型返回 `Unknown`。

### 服务器配置示例

```php
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\WorkerConfig;

// HTTP
WorkerConfig::build([
    'name' => 'http', 'type' => WorkerType::HTTP_SERVER,
    'host' => '0.0.0.0', 'port' => 9501,
    'settings' => ['worker_num' => 4, 'enable_coroutine' => true],
    'callbacks' => [Event::ON_REQUEST => [HttpServer::class, 'onRequest']],
]);

// TCP
WorkerConfig::build([
    'name' => 'tcp', 'type' => WorkerType::TCP_SERVER,
    'host' => '0.0.0.0', 'port' => 9502,
    'callbacks' => [
        Event::ON_CONNECT => [TcpServer::class, 'onConnect'],
        Event::ON_RECEIVE => [TcpServer::class, 'onReceive'],
        Event::ON_CLOSE => [TcpServer::class, 'onClose'],
    ],
]);

// UDP
WorkerConfig::build([
    'name' => 'udp', 'type' => WorkerType::UDP_SERVER,
    'port' => 9504,
    'callbacks' => [Event::ON_PACKET => [UdpServer::class, 'onPacket']],
]);

// WebSocket
WorkerConfig::build([
    'name' => 'websocket', 'type' => WorkerType::WEBSOCKET_SERVER,
    'host' => '0.0.0.0', 'port' => 9503,
    'callbacks' => [
        Event::ON_OPEN => [WebSocketServer::class, 'onOpen'],
        Event::ON_MESSAGE => [WebSocketServer::class, 'onMessage'],
        Event::ON_CLOSE => [WebSocketServer::class, 'onClose'],
    ],
]);
```

### 自定义工作进程

继承 `Worker` 时，`initialize()` 会在构造阶段由容器调用；而 `onWorkerStart()` 等方法**不会自动注册**，需要通过 `callbacks` 显式绑定，或实现 `OnWorkerStartInterface` 后用 `EventBuilder::fromClass()` 生成：

```php
namespace App\Workers;

use Larmias\Engine\Worker;
use Larmias\Contracts\TimerInterface;

class QueueWorker extends Worker
{
    protected function initialize(): void
    {
        // 构造阶段执行，可注入依赖
    }

    public function onWorkerStart(): void
    {
        $timer = $this->getContainer()->get(TimerInterface::class);
        $timer->tick(1000, fn() => $this->processQueue());
    }

    protected function processQueue(): void
    {
        // 处理队列
    }
}
```

```php
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\WorkerConfig;

$kernel->addWorker(WorkerConfig::build([
    'name' => 'queue',
    'type' => WorkerType::WORKER_PROCESS,
    'callbacks' => [
        Event::ON_WORKER_START => [\App\Workers\QueueWorker::class, 'onWorkerStart'],
    ],
]));
```

在 worker 回调中可获取上下文信息：

```php
public function onWorkerStart(): void
{
    $container = $this->getContainer();      // 容器
    $kernel = $this->getKernel();            // 内核
    $name = $this->getName();                // worker 名称
    $workerId = $this->getWorkerId();        // worker 编号
    $engineConfig = $this->getEngineConfig();// 引擎配置
    $workerConfig = $this->getWorkerConfig();// worker 配置
    $settings = $this->getSettings();        // 合并后的设置
}
```

## 运行时契约绑定

`Worker::bind()` 会把当前驱动的实现绑定到容器，因此业务代码应依赖接口而非具体驱动：

| 接口 | 实现来源 |
| --- | --- |
| `Contracts\SignalHandlerInterface` | `Driver::getSignalClass()` |
| `Contracts\EventLoopInterface` | `Driver::getEventLoopClass()` |
| `Contracts\ContextInterface` | `Driver::getContextClass()` |
| `Contracts\TimerInterface` | `Driver::getTimerClass()` |
| `Contracts\Coroutine\CoroutineInterface` | `Driver::getCoroutineClass()` |
| `Contracts\Coroutine\ChannelFactoryInterface` | `Larmias\Engine\Coroutine\ChannelFactory` |
| `Contracts\Worker\WorkerInterface` / `Engine\Contracts\WorkerInterface` | 当前 worker 实例 |

若驱动提供通道实现，`ChannelFactory::setDriver()` 会被设置；若容器中存在 `ContextInterface` 实现，会调用 `Context::setContext()`。这也是协程工具（`go()`、`channel()`、`Timer`）必须在运行容器启动后的 worker 中使用的原因，详见[协程](./coroutine.md)。

## 停止、重载与热更新

- Swoole `MODE_BASE` 的 master 监听 `SIGUSR1`（重载）与 `SIGTERM` / `SIGINT` / `SIGQUIT` / `SIGHUP` / `SIGTSTP`（停止）；`stop()` 通过 pid 文件发信号并轮询等待，`reload()` 平滑拉起 worker。
- Workerman 的 `stop($force)` / `reload($force)` 通过 `Worker::command()` 发送信号：`$force = true` 使用 `SIGINT` / `SIGUSR1`，`false` 使用 `SIGQUIT` / `SIGUSR2`（优雅停止）。
- `CoWorkerScheduler::stop()` 会设置运行标记、清理定时器并取消所有协程；`reload()` 直接抛 `RuntimeException: Cannot support reloading.`。

热更新基于文件监听组件，在 worker 级 `settings.hotUpdate` 中配置：

```php
'settings' => [
    'hotUpdate' => [
        'enabled' => true,
        'driver' => \Larmias\FileWatcher\Driver\Scan::class,
        'scan_interval_time' => 2000,
        'includes' => [app_path('Controller')],
        'excludes' => [],
    ],
],
```

`WorkerHotUpdateProcess` 不会随配置自动注册，需显式绑定为 `Event::ON_WORKER_START` 回调才会在文件变化时调用 `$worker->getKernel()->reload()`。`MODE_WORKER` 下会强制关闭热更新，详见[文件监听](../components/file-watcher.md#运行容器热更新)。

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

use Larmias\Contracts\Tcp\ConnectionInterface;
use Larmias\Contracts\Tcp\OnCloseInterface;
use Larmias\Contracts\Tcp\OnConnectInterface;
use Larmias\Contracts\Tcp\OnReceiveInterface;

class TcpServer implements OnConnectInterface, OnReceiveInterface, OnCloseInterface
{
    public function onConnect(ConnectionInterface $connection): void
    {
        echo "Client connected: {$connection->getId()}\n";
    }

    public function onReceive(ConnectionInterface $connection, mixed $data): void
    {
        $connection->send("Echo: {$data}");
    }

    public function onClose(ConnectionInterface $connection): void
    {
        echo "Client disconnected: {$connection->getId()}\n";
    }
}
```

### WebSocket 服务器

```php
namespace App\Servers;

use Larmias\Contracts\WebSocket\ConnectionInterface;
use Larmias\Contracts\WebSocket\FrameInterface;
use Larmias\Contracts\WebSocket\OnCloseInterface;
use Larmias\Contracts\WebSocket\OnMessageInterface;
use Larmias\Contracts\WebSocket\OnOpenInterface;

class WebSocketServer implements OnOpenInterface, OnMessageInterface, OnCloseInterface
{
    public function onOpen(ConnectionInterface $connection): void
    {
        // 可通过 $connection->getRequest() 获取握手请求
        $connection->send('Welcome');
    }

    public function onMessage(ConnectionInterface $connection, FrameInterface $frame): void
    {
        $connection->send($frame->getData());
    }

    public function onClose(ConnectionInterface $connection): void
    {
        echo "WebSocket disconnected\n";
    }
}
```

::: tip
上述类都实现了契约接口，可直接交给 `EventBuilder::fromClass()` 自动生成回调表，无需手写 `Event::*` 映射。实际项目通常使用更高层的 `larmias/http-server` 与 `larmias/websocket` 组件，可参考 [HTTP 路由](../net/http/routing.md)与 [SocketIO](../net/websocket/socket-io.md)。
:::
