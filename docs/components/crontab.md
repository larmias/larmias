# 定时任务

定时任务组件（`larmias/crontab`）提供基于 cron 表达式的任务调度，支持秒级精度、任务互斥（singleton）、单机执行（onOneServer），并把到点的任务交给执行器处理。

## 安装与配置

```bash
composer require larmias/crontab
```

发布后的 `config/crontab.php`：

```php
return [
    'enable' => true,
    'crontab' => [
        [
            'name' => 'test-task',
            'rule' => '*/5 * * * *',
            'handler' => [TaskHandler::class, 'handle'],
            'singleton' => false,
            'onOneServer' => false,
            'mutexExpires' => 3600,
            'enable' => true,
        ],
    ],
];
```

配置由 `CrontabProcess` 读取：`enable` 为总开关，`crontab` 数组中的每一项会批量加入调度器（`Scheduler::batch()`）。任务项的键对应 `Crontab` 的 `set*` 方法（见下）。

## Cron 表达式

`Parser::isValid()` 接受 **5 段或 6 段**表达式：

```
秒  分  时  日  月  周
*   *   *   *   *   *
|   |   |   |   |   |
|   |   |   |   |   +---- 周 (0-6，周日=0)
|   |   |   |   +-------- 月 (1-12)
|   |   |   +----------- 日 (1-31)
|   |   +-------------- 时 (0-23)
|   +----------------- 分 (0-59)
+-------------------- 秒 (0-59)，仅 6 段时有
```

- 5 段时秒固定为 0（解析时 `array_pop($cron) ?? '0'`）。
- 支持 `*`、`*/n`、`,` 列表、`-` 范围及其组合（如 `1-10/2`）。
- 解析出的时间点由 `Parser::parse($rule, $startTime, $timezone): array` 返回（时间戳数组）；非法表达式抛 `InvalidArgumentException`。

```php
'* * * * *'        // 每分钟（5 段）
'*/5 * * * *'      // 每 5 分钟
'0 * * * *'        // 每小时整点
'0 1 * * *'        // 每天 01:00
'0 9 * * 1-5'      // 工作日 09:00
'0 0 1 * *'        // 每月 1 号 00:00
'*/10 * * * * *'   // 每 10 秒（6 段）
```

## 创建任务

```php
use Larmias\Crontab\Crontab;

$crontab = new Crontab('*/5 * * * *', function () {
    echo "执行时间: " . date('Y-m-d H:i:s') . PHP_EOL;
}, 'test-task');

$crontab = new Crontab('*/5 * * * *', [TaskHandler::class, 'handle'], 'test-task');
```

构造签名：`__construct(string $rule = '', mixed $handler = null, string $name = '')`。

`Crontab` 的常用方法（setter 都返回 `$this`）：

| 方法 | 说明 |
| --- | --- |
| `getName()` / `setName()` | 任务名 |
| `getRule()` / `setRule()` | cron 表达式 |
| `getHandler()` / `setHandler()` | 处理器（闭包、类名字符串 `Class@method`、数组） |
| `isSingleton()` / `setSingleton(bool)` | 是否同一时间只有一个实例运行 |
| `isOnOneServer()` / `setOnOneServer(bool)` | 是否单机执行 |
| `getMutexName()` / `setMutexName()` | 互斥锁名（singleton 模式用） |
| `getMutexExpires()` / `setMutexExpires(int)` | 互斥锁过期秒数 |
| `getExecuteTime()` / `setExecuteTime(int)` | 本次执行时间戳 |
| `isEnable()` / `setEnable(bool)` | 是否启用 |
| `jsonSerialize()` | 序列化为数组 |

`Crontab::parse(array $data)` 可从数组还原任务（配置加载时内部使用）。

## 任务处理器

处理器可以是闭包，或类方法。类方法由容器 `make()` 创建实例、`invoke()` 调用：

```php
class TaskHandler
{
    public function handle()
    {
        return '执行结果';
    }

    // 成功回调（可选），第一参是 Crontab 对象
    public function onFinish(Crontab $crontab, mixed $result): void
    {
        echo "任务 {$crontab->getName()} 完成: {$result}" . PHP_EOL;
    }

    // 异常回调（可选）
    public function onException(Crontab $crontab, \Throwable $e): void
    {
        echo "任务 {$crontab->getName()} 异常: {$e->getMessage()}" . PHP_EOL;
    }
}
```

若 handler 用**数组形式**，`[类名, 方法名, 参数数组]` 的第三个元素会作为参数传给方法：

```php
$crontab = new Crontab('*/5 * * * *', [TaskHandler::class, 'handle', ['arg1', 'arg2']], 'task');
```

字符串形式用 `@` 分隔（`Class@method`），参数只能在数组形式里传。

## 调度与执行

### 组件协作

| 组件 | 职责 |
| --- | --- |
| `Parser` | 解析 cron 表达式，算出待执行时间点 |
| `Scheduler` | 维护任务列表，`schedule()` 生成 `SplQueue`，`run()` 逐项交给执行器 |
| `ExecutorInterface` / `WorkerExecutor` | 按执行时间用定时器延迟触发，处理互斥与单机锁 |
| `TaskWorkerExecutor` | 把任务交给 [任务组件](./task.md) 的 `TaskExecutor` 异步执行 |
| `CrontabProcess` | 集成到运行容器的工作进程入口 |

`CrontabServiceProvider` 默认绑定：`ParserInterface` → `Parser`、`SchedulerInterface` → `Scheduler`、`ExecutorInterface` → `WorkerExecutor`。

### 手动使用调度器

```php
use Larmias\Crontab\Scheduler;
use Larmias\Crontab\Crontab;

/** @var Scheduler $scheduler */
$scheduler = $container->get(Scheduler::class);

$scheduler->add(new Crontab('*/5 * * * *', function () { echo 'tick'; }, 'task1'));
$scheduler->batch([
    new Crontab('*/10 * * * *', function () { echo 'tick10'; }, 'task2'),
]);

$scheduler->run();       // 计算并执行
$queue = $scheduler->schedule();  // 只返回待执行的 SplQueue
```

`Scheduler::schedule()` 遍历任务，把每个到点时间 `clone` 出一份任务（设置 `executeTime`）入队；`run()` 依次调用 `$executor->execute()`。

### 执行器

```php
use Larmias\Crontab\Executor\WorkerExecutor;

/** @var WorkerExecutor $executor */
$executor = $container->get(WorkerExecutor::class);
$executor->execute($crontab);
```

`WorkerExecutor` 继承 `Executor`，构造由容器注入 `ContainerInterface`、`LockerFactoryInterface`、`TimerInterface`：

- `handle()` 只在 `executeTime` 非空时执行；
- `runCallback()` 按 `executeTime - time()` 计算延迟，用 `TimerInterface::after()` 定时触发；
- `singleton` 时用 `LockerFactory` 创建 `mutexName` 锁（键即任务的 mutexName），抢到锁才执行；
- `onOneServer` 时用锁键 `'mutex:crontab' . sha1(name . rule)`，保证多机只有一个执行。

两种锁都存在时，先包 singleton 再包 onOneServer。

### 工作进程集成

```php
use Larmias\Crontab\Process\CrontabProcess;

/** @var CrontabProcess $process */
$process = $container->get(CrontabProcess::class);
$process->onWorkerHandle($worker);   // enable=true 时调用 scheduler->run()
```

`CrontabProcess` 构造为 `(SchedulerInterface $scheduler, ConfigInterface $config)`，从 `config('crontab')` 读取 `enable` 与 `crontab` 列表并批量加入调度器。把它挂到运行容器（engine）的 worker 进程中即可周期调度。

## 与任务组件配合

`TaskWorkerExecutor` 通过 `initialize(TaskExecutorInterface)` 注入任务组件的执行器，把 cron 任务作为异步任务投递，适合耗时较长的定时任务。使用它需在 `config` 中把 `ExecutorInterface` 绑定到 `TaskWorkerExecutor`，并确保 [任务组件](./task.md) 与共享内存服务已就绪。
