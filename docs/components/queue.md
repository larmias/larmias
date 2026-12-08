# 队列组件

队列组件（`larmias/async-queue`）提供异步任务队列，内置 Redis（List）与 Redis Stream 两种驱动，支持延迟任务、失败/超时任务重载与并发消费。

## 安装与配置

```bash
composer require larmias/async-queue
```

发布配置 `config/async_queue.php`（`QueueServiceProvider::boot()` 注册发布）：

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
            'handle_timeout' => 60,      // 任务处理超时（秒），>0 时进入 reserved 集合做超时检测
            'timeout' => 1,              // pop 超时（秒）
            'timespan' => 3,             // 消费间隔（秒）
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
| `QueueDriverInterface` | 驱动契约，`push`/`pop`/`ack`/`fail`/`retry`/`delete`/`flush`/`info` 等 |
| `JobInterface` / `Job` | 消费端拿到的任务封装，提供 `ack()`/`fail()`/`reload()`/`getData()` 等 |
| `JobHandlerInterface` | 任务处理器契约，只有一个 `handle(JobInterface $job): void` |
| `Worker` | 消费者，按驱动 `consumer()` 循环处理 |

## 生产任务

### 获取队列并投递

从容器取 `QueueInterface`（服务提供者已 `bindIf`），也可用 Facade `Larmias\AsyncQueue\Facade\Queue`：

```php
use Larmias\AsyncQueue\Contracts\QueueInterface;
use Larmias\AsyncQueue\Facade\Queue as QueueFacade;

/** @var QueueInterface $queue */
$queue = $container->get(QueueInterface::class);

$message = $queue->push(
    EmailJob::class,                 // handler：处理器类名（字符串）
    ['to' => 'user@example.com', 'subject' => '通知', 'content' => '任务已完成'],    // data
    0,                               // delay 秒
    'emails',                        // 队列名（null 用配置 name）
    3,                               // maxAttempts 最大尝试次数（0 表示失败后进入 failed）
);

echo $message->getMessageId();
// 等价：QueueFacade::push(...)
```

`push(string $handler, array $data = [], int $delay = 0, ?string $queue = null, int $maxAttempts = 0): MessageInterface`。第五个参数 `maxAttempts` 用于限制重试次数，可被任务处理器通过 `$job->getMaxAttempts()` 读取。设为 `0` 时任务失败后直接进入 `failed` 队列。

### 延迟任务

```php
$queue->push(EmailJob::class, $data, 60);   // 60 秒后执行
```

### 切换驱动

```php
$driver = $queue->driver();             // 默认驱动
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

        // 发送成功后确认；处理器抛出的异常由驱动按 maxAttempts 处理。
        $this->sendEmail($data['to'], $data['subject'], $data['content']);
        $job->ack();
    }
}
```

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

### 命令行启动

`QueueServiceProvider` 通过服务发现注册了四个命令（入口脚本以你的应用骨架为准，例如 `php bin/larmias`）：

```bash
# 消费（name 为可选位置参数，指驱动名；--queue/-q 指定队列频道）
php bin/larmias queue:work
php bin/larmias queue:work redis --queue=emails

# 查看队列信息
php bin/larmias queue:info redis

# 清空失败任务
php bin/larmias queue:flush redis --queue=emails

# 重新加载失败任务
php bin/larmias queue:reload redis --queue=emails
```

`queue:info` 接受驱动名。其余三个命令支持`name`（可选位置参数，驱动名）与 `--queue`（`-q`，队列频道名）。

### 编程方式

```php
use Larmias\AsyncQueue\Worker;

/** @var Worker $worker */
$worker = $container->get(Worker::class);
$worker->run('redis', 'emails');   // run(?name, ?queue)
```

`QueueInterface` 的自定义实现需要在 `push()` 签名中接收可选的 `$queue` 和 `$maxAttempts`。实现 `WorkerInterface` 时需提供 `run()` 和 `stop()`。

`Worker::run()` 会调用驱动的 `consumer()` 持续消费；`stop()` 停止，`isRunning()` 查询状态。定时器模式下，内置驱动每轮最多处理 64 条，空闲后等待 1 秒。驱动内部在协程环境（`isTrueAsync()`）下会用 `Concurrent` 并发处理任务。

## 队列管理

通过驱动的 `info()`、`flush()`、`reloadFailMessage()`、`reloadTimeoutMessage()` 管理队列：

```php
$driver = $container->get(QueueInterface::class)->driver('redis');

$info = $driver->info('emails');      // QueueInfoInterface
$info->getWaiting();                  // 等待投递的任务数
$info->toArray()['processing'];       // 已投递、正在处理的任务数
$info->getDelayed();                  // 延迟任务数
$info->getFailed();                   // 失败任务数
$info->getTimeout();                  // 超时任务数

$driver->reloadFailMessage('emails');    // 重载失败任务，返回数量
$driver->reloadTimeoutMessage('emails'); // 重载超时任务，返回数量

$driver->flush('emails', 'failed');   // 清空指定类型
$driver->flush('emails');             // 清空失败任务
```

## 事件

消费过程会派发四个事件，均继承自 `Larmias\AsyncQueue\Events\Event`，公共只读属性 `$message` 为消息对象：

| 事件 | 说明 |
| --- | --- |
| `BeforeHandle` | 任务处理前 |
| `AfterHandle` | 任务成功后 |
| `RetryHandle` | 任务重试，额外属性 `$throwable` |
| `FailedHandle` | 任务失败，额外属性 `$throwable` |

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
        // $event->message 是 MessageInterface
        echo $event->message->getHandler();
    }
}
```

组件自带 `QueueHandleListener`，默认监听这四个事件并记录 `queue` 通道日志。

::: warning 事件字段
事件对象提供的是公共属性 `$message`（以及 `$throwable`），**没有** `getMessage()` / `getThrowable()` 方法。
:::

## 驱动键结构

### Redis 驱动

使用 List + Sorted Set 实现，键格式（`{prefix}{name}` 后接后缀）：

| 后缀 | 用途 |
| --- | --- |
| `:waiting` | 待处理任务列表 |
| `:processing` | 阻塞读取后等待领取的任务，进程退出后由后续消费者接管 |
| `:reserved` | 处理中的任务（`handle_timeout > 0` 时用于超时检测） |
| `:delayed` | 延迟任务（有序集合） |
| `:failed` | 失败任务 |
| `:timeout` | 超时任务 |

### Redis Stream 驱动

基于 Redis 5.0+ Stream 与消费组（`prepareGroup()` 初始化），配置多一个 `maxlength` / `approximate` 控制流长度。提前读到的延迟任务保留原 Stream ID，消费组以有序集合记录到期时间。到期前反复轮询不会追加 Stream 条目。

## 自定义驱动

实现 `QueueDriverInterface` 或使用基类 `Larmias\AsyncQueue\Driver\QueueDriver`。主要方法：

```php
use Larmias\AsyncQueue\Contracts\QueueDriverInterface;
use Larmias\AsyncQueue\Contracts\MessageInterface;

interface QueueDriverInterface
{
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
}
```

::: warning
组件**没有**内置的 `JobMiddleware` 抽象类或任务中间件机制。原文中的「任务中间件」示例属于通用设想，并非本组件 API。如需在任务处理前后插入逻辑，请使用上面的事件系统，或在自己的 `JobHandlerInterface` 实现中包装。
:::

## 服务提供者

`QueueServiceProvider`：

- `register()`：`bindIf` 注册 `QueueInterface` → `Queue`，并通过服务发现注册四个命令；
- `boot()`：注册配置发布 `publish/async_queue.php` → `config/async_queue.php`。
