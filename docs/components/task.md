# 任务组件

任务组件（`larmias/task`）提供基于共享内存服务的分布式任务分发：生产者投递任务，空闲 Worker 领取执行；支持异步投递与同步等待结果。

## 运行前提

组件本身不监听端口，复用 [共享内存服务](../net/tcp/shared-memory.md) 的 TCP 服务端作为任务队列与调度中心。使用前需：

1. 启动一个注册了 `task` 命令与 `TaskProcess` 的共享内存服务端（参见 `tests/Task/server.php`）；
2. 在 `config/task.php` 指向该服务端地址。

主要角色：

| 角色 | 说明 |
| --- | --- |
| `TaskExecutor` | 生产端，投递任务；`syncTask()` 等待结果 |
| `TaskWorker` | 消费端，向服务端订阅并领取任务 |
| `TaskStore` | 服务端内存中的任务队列与 Worker 状态（通过 `StoreManager::task()` 获取） |
| `TaskCommand` | 注册到共享内存服务端的 `task` 命令，负责分派任务 |

## 安装与配置

```bash
composer require larmias/task
```

`TaskServiceProvider` 用 `bindIf` 把 `Larmias\Contracts\TaskExecutorInterface` 与 `Larmias\Task\Contracts\TaskExecutorInterface` 都绑定到 `TaskExecutor`，注册配置发布，并把 `TaskCommand` 注册到共享内存服务端的命令执行器。

发布后的 `config/task.php`：

```php
return [
    'host' => '127.0.0.1',
    'port' => 2000,
    'password' => null,
];
```

`host` / `port` 是共享内存服务端地址，`password` 对应服务端 `auth_password`（若启用）。

## 创建任务

```php
use Larmias\Task\Task;

new Task(
    string|array|Closure $handler,  // 处理器
    array $args = [],               // 参数
    int $priority = 1,              // 优先级
    ?string $id = null,             // 任务 id，null 时用 session_create_id() 生成
);

$task = new Task([MyHandler::class, 'handle'], ['arg1', 'arg2']);  // 数组形式
$task = new Task('MyHandler@handle', ['arg1']);                    // 字符串形式（@ 分隔）
$task = new Task(fn ($a, $b) => $a + $b, [1, 2]);                  // 闭包形式
```

`setId()` / `setHandler()` / `setArgs()` / `setPriority()` 返回 `$this` 可链式调用；对应 `getId()` / `getHandler()` / `getArgs()` / `getPriority()` 读取。

闭包处理器通过 Opis 序列化后传输，不能捕获不可序列化的对象（资源、闭包外部引用等）。

### 处理器回调

处理器为**类方法**时，Worker 执行完会检查实例上的可选回调：

```php
class MyHandler
{
    public function handle(string $arg1, string $arg2): string
    {
        return $arg1 . ' ' . $arg2;
    }

    public function onFinish(Task $task, mixed $result): void {}       // 成功后调用
    public function onException(Task $task, \Throwable $e): void {}    // 抛异常时调用
}
```

`onFinish()` / `onException()` 用 `method_exists()` 检测，不实现不影响执行；**闭包或函数形式的处理器没有这两个回调**。

## 执行任务

从容器取 `TaskExecutorInterface`（或 `TaskExecutor`）：

```php
use Larmias\Task\Contracts\TaskExecutorInterface;

/** @var TaskExecutorInterface $executor */
$executor = $container->get(TaskExecutorInterface::class);

// 异步投递：立即返回 bool
$ok = $executor->execute([EmailHandler::class, 'handle'], ['to' => 'a@b.com']);
$ok = $executor->task(new Task([EmailHandler::class, 'handle'], ['to' => 'a@b.com']));

// 同步执行：等待结果
$result = $executor->syncExecute(fn ($a, $b) => $a + $b, [1, 2]);   // 3
$result = $executor->syncTask(new Task([Calculator::class, 'add'], [5, 3])); // 8
```

| 方法 | 说明 |
| --- | --- |
| `execute(handler, args): bool` | 异步投递，包装成 `Task` 后调用 `task()` |
| `task(Task): bool` | 异步投递一个 Task |
| `syncExecute(handler, args): mixed` | 同步执行，返回结果 |
| `syncTask(Task): mixed` | 同步执行一个 Task，返回结果 |
| `publishTask(Task, bool $async = true): mixed` | 底层发布：`async=true` 投递后立即返回 `true`，`false` 等待结果 |

::: warning 同步等待的限制
同步任务通过协程通道等待结果（`SyncWait`，默认超时 **10 秒**）。**非协程环境下** `syncTask()` / `syncExecute()` 不会真正等待，直接返回 `true`。连接的 `timeout` 配置（默认 3 秒）是连接层超时，与同步等待超时不同。
:::

## Worker（消费端）

```php
use Larmias\Task\TaskWorker;

$worker = new TaskWorker($container, [
    'host' => '127.0.0.1',
    'port' => 2000,
    'password' => null,
]);
$worker->setName('worker-1');   // Worker 名称
$worker->run();                 // 订阅并开始消费（阻塞）
```

`TaskWorker` 的配置会与默认值（`host=127.0.0.1`、`port=2000`、`password=''`）合并；`setName()` / `setStatus()` 返回 `$this` 可链式调用。

`status()` 返回 **int**，对应 `Larmias\Task\Enum\WorkerStatus` 常量：

```php
use Larmias\Task\Enum\WorkerStatus;

WorkerStatus::IDLE;     // 0，空闲
WorkerStatus::RUNNING;  // 1，执行中
WorkerStatus::STOP;     // 2，停止

if ($worker->status() === WorkerStatus::IDLE) {
    // 空闲
}
```

引擎集成时使用 `Larmias\Task\Process\TaskProcess` 作为 Worker 进程入口，它按 `config/task.php` 创建 `TaskWorker`，并把名称设为 `task_worker.{workerId}`。

## TaskStore（服务端任务存储）

`TaskStore` 保存任务队列与 Worker 状态。应通过 `StoreManager::task()` 获取共享内存服务端持有的同一实例，不要自行 `new TaskStore()`：

```php
use Larmias\Task\StoreManager;
use Larmias\Task\Enum\WorkerStatus;

$store = StoreManager::task();
$stores = StoreManager::tasks();   // 所有 TaskStore（多队列场景）

// 任务队列（按 Task::priority 排序，数字大者优先）
$store->publish($task, $publisherId);   // 第二参为发布者连接 id（int 或 null）
$data = $store->pop();                  // ['task' => Task, 'id' => 发布者 id] 或 null
$store->isEmpty();
$store->count();

// Worker 订阅与状态
$store->subscribe($connectionId, 'worker-1');
$store->getInfo($connectionId);              // 全部信息
$store->getInfo($connectionId, 'status');    // 单个字段
$store->setInfo($connectionId, 'status', WorkerStatus::RUNNING);
$store->online();                            // 在线 Worker：id => info
$store->leave($connectionId);                // Worker 离线，返回连接 id，不存在返回 -1

// 任务跟踪
$store->taskPush($taskId, $publisherId);     // 记录任务由谁发布
$store->taskFinish($taskId);                 // 返回发布者 id 并移除记录
$store->taskClear($connectionId);            // 清理该连接相关的任务
```

## 与其他组件的关系

- 依赖 [共享内存服务](../net/tcp/shared-memory.md) 作为传输与队列存储；
- 依赖 [编解码](./codec.md) 的 `FrameProtocol` 做 TCP 拆包；
- 同步任务依赖协程通道与上下文实现跨协程等待。

定时任务请使用 [定时任务组件](./crontab.md)，它有自己的调度机制。
