# 队列组件

队列组件（`larmias/async-queue`）提供异步任务队列，内置 Redis（List）与 Redis Stream 两种驱动，支持延迟任务、失败/超时任务重载与并发消费。

## 安装与配置

```bash
composer require larmias/async-queue
```

`QueueServiceProvider` 用 `bindIf` 注册 `QueueInterface` → `Queue`，并注册四个命令与配置发布。发布后的 `config/async_queue.php`：

```php
use function Larmias\Support\env;

return [
    'default' => env('QUEUE_DRIVER', 'redis'),
    'queues' => [
        'redis' => [
            'driver' => \Larmias\AsyncQueue\Driver\Redis::class,
            'redis_name' => 'default',   // Redis 连接名
            'prefix' => 'queue:',        // 键前缀
            'name' => 'default',         // 默认队列名
            'handle_timeout' => 60,      // 任务处理超时（秒），>0 时进入 reserved 做超时检测
            'timeout' => 1,              // pop 超时（秒）
            'timespan' => 3,             // 空闲时的消费间隔（秒）
        ],
        'redisStream' => [
            'driver' => \Larmias\AsyncQueue\Driver\RedisStream::class,
            'redis_name' => 'default',
            'prefix' => 'queue:',
            'name' => 'default',
            'maxlength' => 0,            // 队列最大长度，0 表示不限制
            'approximate' => false,      // 最大长度是否用近似模式
            'timeout' => 1,
            'timespan' => 3,
        ],
    ],
];
```

`default` 指定默认驱动名（`queues` 的键名）；每个驱动通过 `redis_name` 取 Redis 组件的连接。

## 核心概念

| 对象 | 说明 |
| --- | --- |
| `QueueInterface` / `Queue` | 生产端入口，`push()` 投递任务、`driver()` 取驱动 |
| `MessageInterface` / `Message` | 消息体，含 handler、data、queue、attempts、maxAttempts |
| `QueueDriverInterface` | 驱动契约，`push` / `pop` / `ack` / `fail` / `retry` / `delete` / `flush` / `info` 等 |
| `JobInterface` / `Job` | 消费端拿到的任务封装，提供 `ack()` / `fail()` / `reload()` / `getData()` 等 |
| `JobHandlerInterface` | 任务处理器契约，只有 `handle(JobInterface $job): void` |
| `Worker` | 消费者，持续调用驱动的 `consumer()` |

## 生产任务

从容器取 `QueueInterface`，或用 Facade `Larmias\AsyncQueue\Facade\Queue`：

```php
use Larmias\AsyncQueue\Contracts\QueueInterface;
use Larmias\AsyncQueue\Facade\Queue as QueueFacade;

/** @var QueueInterface $queue */
$queue = $container->get(QueueInterface::class);

$message = $queue->push(
    EmailJob::class,                 // handler：处理器类名
    ['to' => 'user@example.com', 'subject' => '通知'],  // data
    0,                               // delay 秒
    'emails',                        // 队列名（null 用配置 name）
    3,                               // maxAttempts 最大尝试次数
);

echo $message->getMessageId();
// 等价：QueueFacade::push(...)
```

`push(string $handler, array $data = [], int $delay = 0, ?string $queue = null, int $maxAttempts = 0): MessageInterface`。`maxAttempts` 用于限制重试次数，可通过 `$job->getMaxAttempts()` 读取；**`0` 表示不重试**，任务失败后直接进入 `failed` 队列。

延迟任务把第三参数设为秒数即可：

```php
$queue->push(EmailJob::class, $data, 60);   // 60 秒后执行
```

切换驱动（按 `queues` 的键名，实例按名缓存）：

```php
$driver = $queue->driver();              // 默认驱动
$driver = $queue->driver('redisStream'); // 指定驱动
```

## 编写任务处理器

实现 `JobHandlerInterface`，在 `handle()` 中处理任务：

```php
use Larmias\AsyncQueue\Contracts\JobHandlerInterface;
use Larmias\AsyncQueue\Contracts\JobInterface;

class EmailJob implements JobHandlerInterface
{
    public function handle(JobInterface $job): void
    {
        $data = $job->getData();
        $this->sendEmail($data['to'], $data['subject']);
        $job->ack();   // 确认成功
    }
}
```

处理器抛出的异常由驱动按 `maxAttempts` 处理：未达上限则重试，达到上限则进入 `failed` 队列。是否显式调用 `ack()` 取决于需求——不调用时消息仍会按超时 / 重试规则处理。

`JobInterface` 提供的方法：

| 方法 | 说明 |
| --- | --- |
| `getData(): array` | 任务数据 |
| `ack(): bool` | 确认成功，移除任务 |
| `fail(): bool` | 标记为失败 |
| `reload(int $delay = 0): ?MessageInterface` | 重新投递（可延迟） |
| `delete(): bool` | 删除任务 |
| `getAttempts(): int` / `getMaxAttempts(): int` | 当前尝试次数 / 最大尝试次数 |
| `getMessage(): MessageInterface` | 底层消息对象 |

## 消费任务

### 命令行

`QueueServiceProvider` 注册了四个命令（入口脚本以应用骨架为准）：

```bash
# 消费（name 为可选驱动名；--queue/-q 指定队列频道）
php bin/larmias queue:work
php bin/larmias queue:work redis --queue=emails

# 查看队列信息
php bin/larmias queue:info redis

# 清空失败任务
php bin/larmias queue:flush redis --queue=emails

# 重新加载失败任务到待处理队列
php bin/larmias queue:reload redis --queue=emails
```

`queue:info` 只接受可选的驱动名 `name`；其余三个命令还支持 `--queue`（`-q`）。

### 编程方式

```php
use Larmias\AsyncQueue\Worker;

/** @var Worker $worker */
$worker = $container->get(Worker::class);
$worker->run('redis', 'emails');   // run(?name, ?queue)
$worker->stop();                   // 停止
$worker->isRunning();              // 查询状态
```

`Worker` 在协程环境（在协程中且不在 Fiber 中）下持续调用 `consumer()`；非协程下用定时器驱动：实现 `PollingDriverInterface` 的内置驱动按批消费（每批最多 64 条，无消息时降低轮询频率），其他驱动按秒轮询。`stop()` 会移除定时器。

## 队列管理

通过驱动的 `info()` 等方法管理队列：

```php
$driver = $container->get(QueueInterface::class)->driver('redis');

$info = $driver->info('emails');
$info->getWaiting();   // 等待投递的任务数
$info->getDelayed();   // 延迟任务数
$info->getFailed();    // 失败任务数
$info->getTimeout();   // 超时任务数
$info->toArray()['processing'];   // 处理中的任务数

$driver->reloadFailMessage('emails');    // 重载失败任务，返回数量
$driver->reloadTimeoutMessage('emails'); // 重载超时任务，返回数量

$driver->flush('emails', 'failed');   // 清空指定类型
$driver->flush('emails');             // 清空失败任务（默认）
```

驱动差异：

- Redis 驱动：`flush()` 支持 `waiting` / `reserved` / `delayed` / `failed` / `timeout`，不传类型默认清空 `failed`；`reloadFailMessage()` / `reloadTimeoutMessage()` 均可用。
- Redis Stream 驱动：`flush()` 只支持 `failed`（其他类型抛 `QueueException`）；`reloadTimeoutMessage()` 恒返回 `0`（Stream 无独立 timeout 队列）。

## 事件

消费过程派发四个事件，均继承 `Larmias\AsyncQueue\Events\Event`，公共只读属性 `$message` 为消息对象：

| 事件 | 说明 |
| --- | --- |
| `BeforeHandle` | 任务处理前 |
| `AfterHandle` | 任务成功后 |
| `RetryHandle` | 任务重试，额外只读属性 `$throwable` |
| `FailedHandle` | 任务失败，额外只读属性 `$throwable` |

监听示例（监听器实现 `ListenerInterface`，与 [事件](../core/event.md) 一致）：

```php
use Larmias\AsyncQueue\Events\BeforeHandle;
use Larmias\Event\Contracts\ListenerInterface;

class MyQueueListener implements ListenerInterface
{
    public function listen(): array
    {
        return [BeforeHandle::class];
    }

    public function process(object $event): void
    {
        echo $event->message->getHandler();
    }
}
```

::: warning 事件字段与日志监听器
事件对象提供的是公共属性 `$message` / `$throwable`，**没有** `getMessage()` / `getThrowable()` 方法。组件虽自带 `QueueHandleListener`（监听这四个事件并记录 `queue` 通道日志），但**未被自动注册**，需自行在 `config/listeners.php`、服务提供者的 `listener()` 或 `#[Listener]` 注解中注册。
:::

## 自定义驱动

实现 `QueueDriverInterface`，可继承基类 `Larmias\AsyncQueue\Driver\QueueDriver`（已提供 `consumer()` / `retry()` / 消息处理与事件派发）；需容器注入依赖时定义 `initialize()` 方法。主要方法：

```php
public function push(MessageInterface $message, int $delay = 0): MessageInterface;
public function pop(float $timeout = 0, ?string $queue = null): ?MessageInterface;
public function ack(MessageInterface $message): bool;
public function fail(MessageInterface $message): bool;
public function retry(MessageInterface $message, int $delay = 0): ?MessageInterface;
public function delete(MessageInterface $message): bool;
public function consumer(?string $queue = null, ?float $waitTime = null): void;
public function flush(?string $queue = null, ?string $type = null): bool;
public function info(?string $queue = null): QueueInfoInterface;
public function reloadFailMessage(?string $queue = null): int;
public function reloadTimeoutMessage(?string $queue = null): int;
public function getConfig(?string $key = null, mixed $default = null): mixed;
```

协程环境需要并发限制时，可在驱动配置中设置 `concurrent_limit`；否则基类使用 `Parallel` 并发。组件**没有**任务中间件机制，如需在处理前后插入逻辑请使用事件系统。
