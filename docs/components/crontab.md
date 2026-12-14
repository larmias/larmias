# 定时任务

定时任务组件（`larmias/crontab`）提供基于 cron 表达式的秒级调度，支持任务互斥（singleton）、单机执行（onOneServer），并可将到点任务交给本地定时器或[任务组件](./task.md)异步执行。

## 安装与服务注册

```bash
composer require larmias/crontab
```

`CrontabServiceProvider` 由 composer 自动注册，用 `bindIf` 绑定以下接口（可提前绑定覆盖）：

| 接口 | 默认实现 |
| --- | --- |
| `ParserInterface` | `Parser` |
| `SchedulerInterface` | `Scheduler` |
| `ExecutorInterface` | `WorkerExecutor` |

配置发布命令：`php bin/larmias vendor:publish -p Larmias\Crontab\Providers\CrontabServiceProvider`。

## 配置

发布后的 `config/crontab.php` 默认为：

```php
return [
    'enable' => true,
    'crontab' => [],
];
```

`crontab` 列表中的每一项必须是 **`Crontab` 对象**，不能是关联数组（否则 `Scheduler::batch()` 会因类型不匹配抛 `TypeError`）：

```php
use Larmias\Crontab\Crontab;

return [
    'enable' => true,
    'crontab' => [
        new Crontab('*/5 * * * *', [TaskHandler::class, 'handle'], 'test-task'),
        (new Crontab('0 9 * * 1-5', function () { echo '上班打卡'; }, 'workday'))
            ->setSingleton(true),
    ],
];
```

`enable` 为总开关。发布 `config/crontab.php` 且 `enable` 为 `true`（缺省视为 `true`）时，`CrontabServiceProvider` 会自动注册名为 `crontab` 的工作进程（`timespan=1000`）；未发布配置或 `enable=false` 时不注册进程。`CrontabProcess` 构造时读取配置并加入调度器，因此配置变更需重启 worker（新增进程配置需重新执行服务发现）。

## Cron 表达式

`Parser::isValid()` 接受 **5 段或 6 段**表达式，并做严格校验（格式、数值范围、步长均合法才返回 `true`）：

| 段数 | 字段顺序 |
| --- | --- |
| 6 段 | 秒 分 时 日 月 周 |
| 5 段 | 分 时 日 月 周（秒固定为 `0`） |

取值范围：秒/分 `0-59`、时 `0-23`、日 `1-31`、月 `1-12`、周 `0-7`（周日=0 或 7）。月份与星期支持英文缩写（`JAN`-`DEC`、`SUN`-`SAT`，大小写不敏感）。支持 `*`、`*/n`、`a/n`、`,` 列表、`-` 范围及组合（如 `1-10/2`）。步长 `n` 必须大于 0，越界值（如 `60`、`99`）和 `*/0`、`1//2` 等非法写法返回 `false`。

日与周同时被限定时采用标准 cron 语义：**任一命中即执行**（例如 `0 9 1 * 1` 在每月 1 号或每周一执行）；其余情况按字段全部命中判断。

```php
'* * * * *'        // 每分钟
'*/5 * * * *'      // 每 5 分钟
'0 9 * * 1-5'      // 工作日 09:00
'0 0 1 * *'        // 每月 1 号 00:00
'*/10 * * * * *'   // 每 10 秒（6 段）
```

- `Parser::parse(string $rule, mixed $startTime = null, DateTimeZone|string|null $timezone = null): array` 返回当前分钟内的匹配时间戳数组，秒位以当前分钟起点为基准对齐（如 `*/10 * * * * *` 在 `10:00:37` 返回 `10:00:00/10:00:10/.../10:00:50`）。
- `$startTime` 需为 Unix 时间戳，非数字抛 `InvalidArgumentException`；表达式非法（格式、越界值或非法步长）时 `parse()` 抛 `InvalidArgumentException: Invalid cron rule: ...`。

## 创建任务

```php
use Larmias\Crontab\Crontab;

$crontab = new Crontab('*/5 * * * *', function () {
    echo "执行时间: " . date('Y-m-d H:i:s') . PHP_EOL;
}, 'test-task');

$crontab = new Crontab('*/5 * * * *', [TaskHandler::class, 'handle'], 'test-task');
```

构造签名：`__construct(string $rule = '', mixed $handler = null, string $name = '')`。`name` 留空时取类名，互斥锁名默认 `'mutex:' . name`。

常用方法（setter 均返回 `$this`）：

| 方法 | 说明 |
| --- | --- |
| `getName()` / `setName()` | 任务名，调度器以此作为唯一键 |
| `getRule()` / `setRule()` | cron 表达式 |
| `getHandler()` / `setHandler()` | 处理器 |
| `isSingleton()` / `setSingleton(bool)` | 同一时刻是否只允许一个实例执行 |
| `isOnOneServer()` / `setOnOneServer(bool)` | 是否多机只在一个节点执行 |
| `getMutexName()` / `setMutexName()` | 互斥锁名 |
| `getMutexExpires()` / `setMutexExpires(int)` | 锁过期秒数，默认 `3600` |
| `getExecuteTime()` / `setExecuteTime(int)` | 本次执行时间戳 |
| `isEnable()` / `setEnable(bool)` | 是否启用，默认 `true` |
| `jsonSerialize()` | 序列化为数组（闭包经 `opis/closure` 编码） |

`Crontab::parse(array $data)` 可从 `jsonSerialize()` 的结果还原任务，异步投递时由执行器使用。

## 任务处理器

处理器支持以下形式：

| 形式 | 示例 | `onFinish` / `onException` |
| --- | --- | --- |
| 闭包 | `function () { ... }` | 不触发 |
| 类字符串 | `TaskHandler::class . '@handle'` | 触发 |
| 类数组 | `[TaskHandler::class, 'handle']` | 触发 |
| 对象数组 | `[$object, 'handle']` | 不触发 |

容器负责创建处理器实例并注入参数。回调签名：

```php
class TaskHandler
{
    public function handle()
    {
        return '执行结果';
    }

    public function onFinish(Crontab $crontab, mixed $result): void
    {
        echo "任务 {$crontab->getName()} 完成: {$result}" . PHP_EOL;
    }

    public function onException(Crontab $crontab, \Throwable $e): void
    {
        echo "任务 {$crontab->getName()} 异常: {$e->getMessage()}" . PHP_EOL;
    }
}
```

- 类方法处理器抛出的异常会被捕获并交给 `onException()`；没有可用的 `onException()` 时写入 `LoggerInterface`（容器未绑定日志时为静默忽略），**不会**向外抛出。
- `onFinish()` / `onException()` 仅对「由容器创建的实例」（类字符串、类数组形式）生效；闭包和现成对象不会触发。
- `[TaskHandler::class, 'handle', ['arg1']]` 的第三个元素会作为调用参数传入方法；`Class@method` 形式同样支持。

## 调度器

```php
use Larmias\Crontab\Contracts\SchedulerInterface;

/** @var SchedulerInterface $scheduler */
$scheduler = $container->get(SchedulerInterface::class);

$scheduler->add(new Crontab('*/5 * * * *', function () { echo 'tick'; }, 'task1'));
$scheduler->batch([
    new Crontab('*/10 * * * *', function () { echo 'tick10'; }, 'task2'),
]);

$scheduler->run();               // 计算到点任务并执行
$queue = $scheduler->schedule(); // 只返回待执行的 SplQueue
```

- `add()` 静默忽略任务名为空、表达式为空、处理器为空或表达式非法的任务；同名任务后加入的会覆盖先加入的。
- `schedule()` 每次返回新队列，并按「任务名 + 时间戳」去重，同一 occurrence 只入队一次；超过 2 秒的历史时间点不会再回补，避免进程恢复后集中执行。
- `run()` 同一秒内重复调用只调度一次，即使工作进程的 `process_tick_interval` 很小也不会空转。
- 单个任务的规则解析或执行异常会被隔离，写入 `LoggerInterface`（容器未绑定时静默忽略），不会中断其他任务或导致 worker 退出；同一非法规则在规则变更前只记录一次。
- `batch()` 的每一项必须是 `Crontab` 对象，否则抛出 `InvalidArgumentException`。

## 执行器

`ExecutorInterface` 默认绑定 `WorkerExecutor`，在本进程用定时器触发任务，并处理互斥与单机锁。

```php
use Larmias\Crontab\Contracts\ExecutorInterface;
use Larmias\Crontab\Executor\WorkerExecutor;

/** @var WorkerExecutor $executor */
$executor = $container->get(ExecutorInterface::class);
$executor->execute($crontab);
```

行为要点：

- 仅当任务的 `executeTime` 非空时才执行；按与当前时间的差值延时触发（已过点则立即触发）。
- `singleton=true`：以 `mutexName` 为锁键，抢到锁才执行。
- `onOneServer=true`：以 `'mutex:crontab' . sha1(name . rule)` 为锁键，保证多机只有一个节点执行。
- `mutexExpires` 以秒为单位，传给锁组件时会转换为毫秒（锁组件的 ttl 为毫秒）。
- 两者同时开启时先加 onOneServer 锁、再加 singleton 锁。

耗时任务可改用 `TaskWorkerExecutor`，把到点任务序列化后投递给[任务组件](./task.md)异步执行。需在容器中覆盖绑定，并确保任务组件与共享内存服务已就绪：

```php
use Larmias\Crontab\Contracts\ExecutorInterface;
use Larmias\Crontab\Executor\TaskWorkerExecutor;

$container->bind(ExecutorInterface::class, TaskWorkerExecutor::class);
```

`TaskWorkerExecutor` 通过构造器注入 `TaskExecutorInterface`；`singleton` / `onOneServer` 的锁逻辑在任务侧执行时同样生效。

## 工作进程集成

`CrontabProcess` 实现 `OnWorkerHandleInterface`，在 worker 每次 handle 时触发一轮调度。`config/crontab.php` 的 `enable` 为 `true` 时，`CrontabServiceProvider::boot()` 会自动注册该进程：

```php
$this->addProcess(CrontabProcess::class, 'crontab', 1, ['timespan' => 1000]);
```

构造依赖 `SchedulerInterface`、`ParserInterface` 与 `ConfigInterface`，从 `config('crontab')` 读取 `enable` 与任务列表；配置项不是 `Crontab` 对象时抛出 `UnexpectedValueException`，cron 表达式非法时抛出 `InvalidArgumentException`。如需自定义进程名或轮询间隔，可自行调用 `addProcess()` 覆盖。

## API 速查

| 类 / 接口 | 方法 |
| --- | --- |
| `Crontab` | `parse()`、`getName/setName()`、`getRule/setRule()`、`getHandler/setHandler()`、`isSingleton/setSingleton()`、`isOnOneServer/setOnOneServer()`、`getMutexName/setMutexName()`、`getMutexExpires/setMutexExpires()`、`getExecuteTime/setExecuteTime()`、`isEnable/setEnable()`、`jsonSerialize()` |
| `ParserInterface` | `parse()`、`isValid()` |
| `SchedulerInterface` | `add()`、`batch()`、`run()`、`schedule()` |
| `ExecutorInterface` | `execute()` |
| `CrontabProcess` | `onWorkerHandle()` |
