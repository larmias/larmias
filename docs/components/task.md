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
    'sync_timeout' => 10.0,   // 同步等待结果的超时时间（秒）
    'task_timeout' => 0,      // 单个任务执行超时（秒），0 表示不启用
    'max_queue' => 0,         // 服务端待调度队列上限，0 表示不限制
    'max_retries' => 0,       // worker 断线/超时后的额外重试次数，0 表示不重试
    'retry_delay' => 0.0,     // 重试延迟（秒）
    'max_failed' => 1000,     // 死信列表上限，0 表示不限制
    'allow_closure' => true,  // 是否允许闭包处理器，生产环境建议关闭
    'slots' => 1,             // worker 单次预取/在途任务上限
];
```

`host` / `port` 是共享内存服务端地址，`password` 对应服务端 `auth_password`（若启用）。`task_timeout` 需要在服务端读取：超时后服务端会向发布者回执失败，并把执行该任务的 worker 标记为停止派发；配置 `max_retries` 后会先按 `retry_delay` 重新入队，达到上限才进入死信。

## 创建任务

```php
use Larmias\Task\Task;

new Task(
    string|array|Closure $handler,  // 处理器
    array $args = [],               // 参数
    int $priority = 1,              // 优先级
    ?string $id = null,             // 任务 id，null 时自动生成随机 id
);

$task = new Task([MyHandler::class, 'handle'], ['arg1', 'arg2']);  // 数组形式
$task = new Task('MyHandler@handle', ['arg1']);                    // 字符串形式（@ 分隔）
$task = new Task(fn ($a, $b) => $a + $b, [1, 2]);                  // 闭包形式
```

`setId()` / `setHandler()` / `setArgs()` / `setPriority()` 返回 `$this` 可链式调用；对应 `getId()` / `getHandler()` / `getArgs()` / `getPriority()` 读取。

::: warning 参数必须可 JSON 往返
任务参数会随命令以 JSON 传输，`Task` 构造时会做校验：参数里不能出现 `Closure`、资源或未实现 `JsonSerializable` 的对象，否则直接抛 `Larmias\Task\Exceptions\TaskException`。
执行结果同样会以 JSON 回传，对象会还原为关联数组；需要保留类型时请在处理器内自行转换。
:::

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

`onFinish()` / `onException()` 用 `method_exists()` 检测，不实现不影响执行；**闭包或函数形式的处理器没有这两个回调**。另外只有实例化执行的类方法才会触发回调：如果 `[Class::class, 'method']` 是静态方法且可直接调用，Worker 不会创建实例，也就不会触发 `onFinish()` / `onException()`。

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
| `execute(handler, args): bool` | 异步投递，返回是否成功写入发送队列 |
| `task(Task): bool` | 异步投递一个 Task |
| `syncExecute(handler, args): mixed` | 同步执行，返回结果或抛异常 |
| `syncTask(Task): mixed` | 同步执行一个 Task，返回结果或抛异常 |
| `publishTask(Task, bool $async = true): mixed` | 底层发布：`async=true` 投递后立即返回 bool，`false` 等待结果 |
| `close(): void` | 关闭生产者连接 |

::: warning 同步等待的限制
同步任务通过协程通道等待结果（`SyncWait`，超时由 `task.sync_timeout` 控制，默认 10 秒），**必须在协程/事件循环中调用**，否则抛 `TaskException`。等待超时抛 `TaskTimeoutException`；服务端拒绝任务（例如反序列化失败）会通过错误帧提前结束等待。
:::

::: tip 任务失败也会回传
Worker 执行异常时不再静默返回 `null`：执行结果会携带 `success=false` 与错误信息，`syncTask()` / `syncExecute()` 会抛出 `TaskException`。异步投递失败（连接不可用、参数不可序列化）也会抛异常。
:::

## Worker（消费端）

```php
use Larmias\Task\TaskWorker;

$worker = new TaskWorker($container, [
    'host' => '127.0.0.1',
    'port' => 2000,
    'password' => null,
]);
$worker->setName('worker-1');   // Worker 名称，未设置时使用 task_worker.{pid}
$worker->run();                 // 建立连接并订阅，随后返回（消费由事件循环驱动）
```

`run()` 不会阻塞：它注册连接成功回调并建立异步连接，首次连接成功和后续重连都会自动重新订阅，Worker 掉线恢复后不会静默停产。`TaskWorker` 的配置会与默认值（`host=127.0.0.1`、`port=2000`、`password=''`）合并；`setName()` / `setStatus()` 返回 `$this` 可链式调用。

Worker 状态由服务端维护（订阅、派发、finish、超时、断线），`setStatus()` 只更新本地 `status()` 返回值，不再产生额外的状态上报帧。`slots > 1` 时服务端会一次预取多个任务下发，Worker 仍按顺序执行，减少派发往返和 tick 延迟。

::: warning handler 必须非阻塞
任务在 Worker 的事件循环回调中同步执行。handler 内使用 `sleep()`、同步 IO 或长时间计算会阻塞同一进程的共享内存客户端（心跳、断线处理、重连都会停摆）。耗时任务请拆分为多个小任务，或在 handler 内自行使用协程/异步方式。
:::

::: warning 断线与重投
Worker 连接断开时，服务端会把该 Worker 正在执行的任务重新入队（至少一次语义），任务可能被执行两次；handler 需要具备幂等性。配置 `task_timeout` 后，超时任务会向发布者回执失败并把 Worker 标记为停止派发。
:::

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

// 运行参数
$store->configure([
    'max_queue' => 10000,   // 0 不限制
    'max_retries' => 3,
    'retry_delay' => 5.0,
    'max_failed' => 1000,
]);
$store->setTimeout(30);                 // 任务执行超时（秒），0 表示不启用

// 任务队列（按 Task::priority 排序，数字大者优先）
$store->publish($task, $publisherId);   // 第二参为发布者连接 id（int 或 null，null 表示不通知结果）
$store->publishRaw($payload, $publisherId); // 服务端内部使用：直接排队原始载荷，不反序列化闭包
$data = $store->pop();                  // ['task' => Task|array, 'id' => 发布者 id, 'attempts' => 次数] 或 null
$store->isEmpty();
$store->count();

// Worker 订阅与状态（slots 为单次预取/在途上限）
$store->subscribe($connectionId, 'worker-1', 4);   // 同时把状态标记为 IDLE
$store->getInfo($connectionId);              // 全部信息，未订阅返回 null
$store->getInfo($connectionId, 'status');    // 单个字段
$store->setInfo($connectionId, 'status', WorkerStatus::RUNNING);
$store->online();                            // 在线 Worker：id => info
$store->leave($connectionId);                // Worker 离线，返回连接 id，不存在返回 -1

// 任务跟踪与重试
$store->taskAssign($taskId, $workerId, $task, $publisherId, $attempts); // 登记归属、次数与截止时间
$store->taskFinish($taskId, $workerId);      // 校验 worker 归属，返回任务记录或 null
$store->taskExpire(microtime(true));         // 取出并移除已超时任务
$store->taskClear($connectionId);            // 移除该连接作为 worker 或发布者的任务记录并返回
$store->taskRetry($record, 'error');         // 按重试策略重新入队，返回 false 表示已进入死信
$store->promoteRetries(microtime(true));     // 把到期的延迟重试任务移入调度队列

// 监控
$store->stats();        // queued/delayed/inflight/failed/workers/metrics
$store->failed();       // 死信列表
$store->clearFailed();  // 清空死信
```

也可以直接通过 `task` 命令读取运维数据：`task:stats`、`task:failed`、`task:clearFailed`、`task:online`。

## 与其他组件的关系

- 依赖 [共享内存服务](../net/tcp/shared-memory.md) 作为传输与队列存储；
- 依赖 [编解码](./codec.md) 的 `FrameProtocol` 做 TCP 拆包；
- 同步任务依赖协程通道与上下文实现跨协程等待。

::: danger 安全提示
任务处理器（尤其是闭包）会在 Worker 进程中反序列化并执行，等价于远程代码执行能力。共享内存服务的端口只应暴露给可信网络，并务必配置 `auth_password`；不要把任务服务端直接暴露到公网。生产环境建议设置 `allow_closure => false`，只允许 `Class@method` 或 `[class, method]` 形式。
:::

::: warning 重试与死信
`max_retries` 只针对基础设施失败（Worker 断线、执行超时）：失败任务按 `retry_delay` 延迟重新入队，超过次数后进入死信并通过 `task:failed` 查看；handler 自身的业务异常直接回执失败，不自动重试。重试是至少一次语义，handler 需要幂等。
:::

::: warning 持久化
共享内存服务开启 `persist_file` 时，TaskStore 会尽力参与持久化：待执行、延迟重试、死信与停机时正在执行的任务会一起保存，重启后重新入队（至少一次语义，可能重复执行）。可设置 `persist_interval`（秒）做周期快照；含有不可序列化参数的任务会导致该存储跳过持久化并记录警告。
:::

定时任务请使用 [定时任务组件](./crontab.md)，它有自己的调度机制。
