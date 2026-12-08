# 任务组件

任务组件（`larmias/task`）提供基于**共享内存服务**的分布式任务分发：生产者把任务投递到服务端，空闲的 Worker 领取并执行；支持异步投递与同步等待结果。

## 工作原理

任务组件本身不监听端口，它复用 [共享内存服务](../net/tcp/shared-memory.md) 的 TCP 服务端作为任务队列与调度中心：

```
生产者 TaskExecutor ──TCP(task 命令)──> 共享内存服务端
                                          │ TaskStore（任务队列 + Worker 状态）
                                          │ TaskCommand::onTick() 调度
                                          ▼
                              Worker（TaskWorker）──领取并执行──> 回调 onFinish / onException
```

- **TaskExecutor**：生产端，把任务发布到服务端；`syncTask()` 会等待结果返回。
- **TaskWorker**：消费端，向服务端订阅，领取任务并调用处理器。
- **TaskStore**：服务端内存中的任务队列与 Worker 状态（通过 `StoreManager::task()` 获取）。
- **TaskCommand**：注册到共享内存服务端的 `task` 命令，`onTick()` 负责把任务分派给空闲 Worker。
- **SyncWait + Channel**：同步任务的等待器，按任务 id 等待结果。

因此使用该组件有两个前提：

1. 先启动一个共享内存服务端（TCP，注册 `task` 命令与 `TaskProcess`）；
2. `config/task.php` 指向该服务端的地址。

## 安装与配置

```bash
composer require larmias/task
```

服务提供者在 `register()` 中把 `TaskExecutor` 绑定到 `TaskExecutorInterface`（契约与组件各一个）；`boot()` 中注册配置发布，并把 `TaskCommand` 注册到共享内存服务端的命令执行器。

发布后的 `config/task.php`：

```php
return [
    'host' => '127.0.0.1',
    'port' => 2000,
    'password' => null,
];
```

`host` / `port` 是共享内存服务端地址，`password` 是服务端 `auth_password`（若启用）。

## 创建任务

`Larmias\Task\Task` 的构造签名：

```php
new Task(
    string|array|Closure $handler,  // 处理器
    array $args = [],                // 参数
    int $priority = 1,               // 优先级
    ?string $id = null,              // 任务 id，null 时用 session_create_id() 生成
);
```

```php
use Larmias\Task\Task;

$task = new Task([MyHandler::class, 'handle'], ['arg1', 'arg2']);  // 数组形式
$task = new Task('MyHandler@handle', ['arg1']);                    // 字符串形式（@ 分隔）
$task = new Task(fn ($a, $b) => $a + $b, [1, 2]);                  // 闭包形式

$task->setPriority(10);
$task->getId();       // 任务 id
$task->getHandler();  // 处理器
$task->getArgs();     // 参数
$task->getPriority(); // 优先级
```

闭包处理器会通过 Opis 序列化后传输（`Task::parse()` 在消费端还原），因此闭包不能捕获不可序列化的对象。

### 处理器回调

当处理器是类方法时，Worker 执行完会检查实例上的回调方法：

```php
class MyHandler
{
    public function handle(string $arg1, string $arg2): string
    {
        return $arg1 . ' ' . $arg2;
    }

    // 执行成功后调用（可选）
    public function onFinish(Task $task, mixed $result): void
    {
        echo "任务 {$task->getId()} 完成\n";
    }

    // 执行抛异常时调用（可选）
    public function onException(Task $task, \Throwable $e): void
    {
        echo "任务 {$task->getId()} 失败：{$e->getMessage()}\n";
    }
}
```

`onFinish` / `onException` 通过 `method_exists()` 检测，不实现也不影响任务执行。

## 执行任务

`TaskExecutor` 由容器注入 `ContainerInterface` 与 `ConfigInterface`，内部创建到共享内存服务端的连接：

```php
use Larmias\Task\TaskExecutor;

/** @var TaskExecutor $executor */
$executor = $container->get(TaskExecutor::class);

// 异步投递：立即返回 bool
$ok = $executor->execute([EmailHandler::class, 'handle'], ['to' => 'a@b.com']);
$ok = $executor->task(new Task([EmailHandler::class, 'handle'], ['to' => 'a@b.com']));

// 同步执行：等待结果返回（超时由 SyncWait 的 timeout 决定，默认 10 秒）
$result = $executor->syncExecute(fn ($a, $b) => $a + $b, [1, 2]);   // 3
$result = $executor->syncTask(new Task([Calculator::class, 'add'], [5, 3])); // 8
```

| 方法 | 说明 |
| --- | --- |
| `execute(handler, args): bool` | 异步投递，包装成 `Task` 后调用 `task()` |
| `task(Task): bool` | 异步投递一个 Task |
| `syncExecute(handler, args): mixed` | 同步执行，返回结果 |
| `syncTask(Task): mixed` | 同步执行一个 Task，返回结果 |
| `publishTask(Task, bool $async = true): mixed` | 底层发布：`async=true` 投递后立即回 `true`，`false` 等待结果 |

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

`TaskWorker::run()` 向服务端订阅，收到任务后：

1. 把状态置为 `RUNNING`；
2. `Task::parse()` 还原任务，`runTask()` 调用处理器；
3. 处理完成调用 `onFinish()` / `onException()`（若有）；
4. 通过 `finish()` 把结果回传给发布者（同步任务据此拿到结果）；
5. 状态复位为 `IDLE`。

### Worker 状态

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

`setName()` / `setStatus()` 返回 `$this` 可链式调用。

## 服务端调度

任务分发由注册在共享内存服务端上的 `TaskCommand` 完成：

- `TaskCommand::COMMAND_NAME` 为 `'task'`，由 `TaskServiceProvider::boot()` 注册到 `CommandExecutorInterface`；
- `onTick()` 每次 tick 遍历所有 `TaskStore`，对队列中的任务找一个 `IDLE` 的在线 Worker，通过 `ConnectionManager` 把任务发送给它，并把该 Worker 置为 `RUNNING`；
- `onClose()` 在 Worker 断线时清除其订阅与未完成任务。

`TaskProcess` 是集成到引擎中的任务进程入口。一个典型的测试服务端用 `EngineConfig` 同时启动共享内存 TCP Worker（`SharedMemoryServer` 的 connect/receive/close 回调）与 `TaskProcess` 进程，并配 `FrameProtocol` 解决粘包——参见 `tests/Task/server.php`。

## TaskStore（服务端任务存储）

`TaskStore` 保存任务队列与 Worker 状态。应通过 `StoreManager::task()` 获取**共享内存服务端持有的同一实例**，不要自行 `new TaskStore()`（那会得到一个隔离的、与调度无关的空存储）：

```php
use Larmias\Task\StoreManager;
use Larmias\Task\Enum\WorkerStatus;

$store = StoreManager::task();
$stores = StoreManager::tasks();   // 所有 TaskStore（多队列场景）

// 任务队列
$store->publish($task, $publisherId);   // 发布任务，第二参为发布者连接 id（int 或 null）
$data = $store->pop();                  // 取出 ['task' => Task, 'id' => 发布者 id]
$store->isEmpty();
$store->count();

// Worker 订阅与状态（连接 id 为 int）
$store->subscribe($connectionId, 'worker-1');
$store->getInfo($connectionId);              // 全部信息
$store->getInfo($connectionId, 'status');    // 单个字段
$store->setInfo($connectionId, 'status', WorkerStatus::RUNNING);
$store->online();                            // 在线 Worker：id => info
$store->leave($connectionId);                // Worker 离线

// 任务跟踪
$store->taskPush($taskId, $publisherId);     // 记录任务由谁发布
$store->taskFinish($taskId);                 // 返回发布者 id
$store->taskClear($connectionId);            // 清理该 Worker 的任务
```

## 序列化

`Task` 实现了 `JsonSerializable`，`jsonSerialize()` 产出含 `handler` / `args` / `priority` / `id` 的数组；`Task::parse(array $data)` 从数组还原。处理器为闭包时，`handler` 会被序列化为带 `type=closure` 的结构（含 Opis 序列化数据与 PHP 版本标记），消费端按版本还原。

## 与其它组件的关系

- 依赖 [共享内存服务](../net/tcp/shared-memory.md) 作为传输与队列存储；
- 依赖 [编解码](./codec.md) 的 `FrameProtocol` 做 TCP 拆包；
- 同步任务依赖 [协程](../core/coroutine.md) 的通道与 [上下文](../core/coroutine.md)（SyncWait 通过 `ChannelFactoryInterface` 与 `ContextInterface` 实现跨协程等待）。

::: warning
原文中的「异步邮件」「数据处理」「批量任务」「定时任务」等实际应用章节，示例把 `TaskExecutor` 当成可直接 `new` 并忽略共享内存服务端前提，容易误导；本页改为聚焦真实 API 与运行架构。定时任务请用 [定时任务组件](./crontab.md)，它有自己的调度机制。
:::
