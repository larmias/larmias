# 队列组件

队列组件提供了强大的异步任务处理功能，支持多种队列驱动、任务重试、延迟执行和失败处理。

## 安装与配置

### 安装

```bash
composer require larmias/async-queue
```

### 配置
```php
// 配置文件 config/async_queue.php
return [
    // 默认队列驱动
    'default' => env('QUEUE_DRIVER', 'redis'),

    // 队列配置
    'queues' => [
        'redis' => [
            'driver' => \Larmias\AsyncQueue\Driver\Redis::class,
            // Redis 连接名称
            'redis_name' => 'default',
            // 键前缀
            'prefix' => 'queue:',
            // 默认队列名称
            'name' => 'default',
            // 任务处理超时时间（秒）
            'handle_timeout' => 0,
            // pop超时时间（秒）
            'timeout' => 1,
            // 消费间隔（秒）
            'timespan' => 3,
        ],
        'redisStream' => [
            'driver' => \Larmias\AsyncQueue\Driver\RedisStream::class,
            // Redis 连接名称
            'redis_name' => 'default',
            // 键前缀
            'prefix' => 'queue:',
            // 默认队列名称
            'name' => 'default',
            // 任务处理超时时间（秒）
            'handle_timeout' => 0,
            // pop超时时间（秒）
            'timeout' => 1,
            // 消费间隔（秒）
            'timespan' => 3,
        ],
    ],
];
```

## 基本使用

### 创建任务处理器

任务处理器是处理队列任务的具体类，需要实现 `JobHandlerInterface` 接口：

```php
use Larmias\AsyncQueue\Contracts\JobHandlerInterface;
use Larmias\AsyncQueue\Contracts\JobInterface;

class EmailJob implements JobHandlerInterface
{
    /**
     * 处理队列任务
     */
    public function handle(JobInterface $job): void
    {
        // 获取任务数据
        $data = $job->getData();

        // 处理邮件发送逻辑
        $this->sendEmail($data['to'], $data['subject'], $data['content']);

        // 任务处理成功，确认任务
        $job->ack();

        echo "邮件发送成功: " . $data['to'] . PHP_EOL;
    }

    protected function sendEmail(string $to, string $subject, string $content): void
    {
        // 实际的邮件发送逻辑
        // ...
    }
}
```

### 推送任务到队列

```php
use Larmias\AsyncQueue\Queue;

// 获取队列实例
$queue = new Queue($container, $config);

// 推送任务到队列
$message = $queue->push(EmailJob::class, [
    'to' => 'user@example.com',
    'subject' => 'Welcome',
    'content' => 'Thank you for registering!',
]);

echo "任务ID: " . $message->getMessageId() . PHP_EOL;
```

### 延迟任务

```php
// 延迟60秒后执行任务
$queue->push(EmailJob::class, [
    'to' => 'user@example.com',
    'subject' => 'Welcome',
    'content' => 'Thank you for registering!',
], 60);
```

### 使用不同的队列

```php
// 推送到指定队列
$message = $queue->push(EmailJob::class, $data, 0, 'emails');

// 使用不同的队列驱动
$redisQueue = $queue->driver('redis');
$redisStreamQueue = $queue->driver('redisStream');
```

## 队列驱动

### Redis 驱动

Redis 驱动使用 Redis 的列表和有序集合来实现队列功能：

```php
// 配置 Redis 驱动
'redis' => [
    'driver' => \Larmias\AsyncQueue\Driver\Redis::class,
    'redis_name' => 'default',
    'prefix' => 'queue:',
    'name' => 'default',
    'handle_timeout' => 0,
    'timeout' => 1,
    'timespan' => 3,
],
```

Redis 驱动使用以下键结构：

- `{prefix}{name}:waiting` - 等待处理的任务列表
- `{prefix}{name}:reserved` - 正在处理的任务（有序集合）
- `{prefix}{name}:delayed` - 延迟执行的任务（有序集合）
- `{prefix}{name}:failed` - 失败的任务列表
- `{prefix}{name}:timeout` - 超时的任务列表

### Redis Stream 驱动

Redis Stream 驱动使用 Redis 5.0+ 的 Stream 数据结构实现队列功能：

```php
// 配置 Redis Stream 驱动
'redisStream' => [
    'driver' => \Larmias\AsyncQueue\Driver\RedisStream::class,
    'redis_name' => 'default',
    'prefix' => 'queue:',
    'name' => 'default',
    'handle_timeout' => 0,
    'timeout' => 1,
    'timespan' => 3,
],
```

## 任务状态管理

### 任务确认

任务处理成功后，需要调用 `ack()` 方法确认任务：

```php
public function handle(JobInterface $job): void
{
    try {
        // 处理任务逻辑
        $this->processTask($job->getData());

        // 任务处理成功，确认任务
        $job->ack();
    } catch (\Exception $e) {
        // 任务处理失败，标记为失败
        $job->fail();
        throw $e;
    }
}
```

### 任务重试

```php
public function handle(JobInterface $job): void
{
    try {
        // 处理任务逻辑
        $this->processTask($job->getData());

        // 任务处理成功，确认任务
        $job->ack();
    } catch (\Exception $e) {
        // 检查重试次数
        if ($job->getAttempts() < $job->getMaxAttempts()) {
            // 重新加载任务，延迟10秒后重试
            $job->reload(10);
        } else {
            // 超过最大重试次数，标记为失败
            $job->fail();
        }
        throw $e;
    }
}
```

### 任务删除

```php
// 手动删除任务
$job->delete();
```

## 队列管理

### 获取队列信息

```php
use Larmias\AsyncQueue\Driver\Redis;

$driver = new Redis($config);
$info = $driver->info('emails');

echo "等待任务数: " . $info->getWaiting() . PHP_EOL;
echo "延迟任务数: " . $info->getDelayed() . PHP_EOL;
echo "失败任务数: " . $info->getFailed() . PHP_EOL;
echo "超时任务数: " . $info->getTimeout() . PHP_EOL;
```

### 重新加载失败任务

```php
// 重新加载所有失败任务
$count = $driver->reloadFailMessage('emails');
echo "重新加载了 {$count} 个失败任务" . PHP_EOL;

// 重新加载所有超时任务
$count = $driver->reloadTimeoutMessage('emails');
echo "重新加载了 {$count} 个超时任务" . PHP_EOL;
```

### 清空队列

```php
// 清空指定类型的队列
$driver->flush('emails', 'failed');
$driver->flush('emails', 'timeout');

// 清空所有失败任务
$driver->flush('emails');
```

## 命令行工具

队列组件提供了几个有用的命令行工具：

### queue:info

查看队列信息：

```bash
# 查看默认队列信息
php bin/larmias.php queue:info

# 查看指定队列信息
php bin/larmias.php queue:info redis --queue=emails
```

### queue:flush-failed

清空失败任务：

```bash
# 清空默认队列的失败任务
php bin/larmias.php queue:flush-failed

# 清空指定队列的失败任务
php bin/larmias.php queue:flush-failed redis --queue=emails
```

### queue:reload-failed

重新加载失败任务：

```bash
# 重新加载默认队列的失败任务
php bin/larmias.php queue:reload-failed

# 重新加载指定队列的失败任务
php bin/larmias.php queue:reload-failed redis --queue=emails
```

## 事件系统

队列组件提供了多个事件，可以在任务处理的不同阶段执行自定义逻辑：

```php
use Larmias\Event\EventDispatcher;

// 注册事件监听器
$eventDispatcher = new EventDispatcher();

// 任务处理前事件
$eventDispatcher->listen(BeforeHandle::class, function (BeforeHandle $event) {
    echo "任务开始处理: " . $event->getMessage()->getMessageId() . PHP_EOL;
});

// 任务处理后事件
$eventDispatcher->listen(AfterHandle::class, function (AfterHandle $event) {
    echo "任务处理完成: " . $event->getMessage()->getMessageId() . PHP_EOL;
});

// 任务重试事件
$eventDispatcher->listen(RetryHandle::class, function (RetryHandle $event) {
    echo "任务重试: " . $event->getMessage()->getMessageId() .
         ", 第 " . $event->getMessage()->getAttempts() . " 次重试" . PHP_EOL;
});

// 任务失败事件
$eventDispatcher->listen(FailedHandle::class, function (FailedHandle $event) {
    echo "任务失败: " . $event->getMessage()->getMessageId() . PHP_EOL;
});
```

## 高级用法

### 自定义队列驱动

可以通过实现 `QueueDriverInterface` 接口来创建自定义队列驱动：

```php
use Larmias\AsyncQueue\Contracts\QueueDriverInterface;
use Larmias\AsyncQueue\Contracts\MessageInterface;

class CustomQueueDriver implements QueueDriverInterface
{
    public function push(MessageInterface $message, int $delay = 0): MessageInterface
    {
        // 实现推送任务逻辑
    }

    public function pop(float $timeout = 0, ?string $queue = null): ?MessageInterface
    {
        // 实现获取任务逻辑
    }

    public function ack(MessageInterface $message): bool
    {
        // 实现确认任务逻辑
    }

    public function fail(MessageInterface $message): bool
    {
        // 实现任务失败逻辑
    }

    public function delete(MessageInterface $message): bool
    {
        // 实现删除任务逻辑
    }

    // 实现其他必要方法...
}
```

### 任务中间件

可以使用中间件模式处理任务：

```php
abstract class JobMiddleware
{
    abstract public function handle(JobInterface $job, callable $next): void;
}

class LoggingMiddleware extends JobMiddleware
{
    public function handle(JobInterface $job, callable $next): void
    {
        $startTime = microtime(true);

        // 记录任务开始
        echo "任务开始: " . $job->getMessage()->getMessageId() . PHP_EOL;

        try {
            // 执行下一个中间件或任务处理器
            $next($job);

            // 记录任务完成
            $endTime = microtime(true);
            echo "任务完成: " . $job->getMessage()->getMessageId() .
                 ", 耗时: " . ($endTime - $startTime) . " 秒" . PHP_EOL;
        } catch (\Exception $e) {
            // 记录任务失败
            echo "任务失败: " . $job->getMessage()->getMessageId() .
                 ", 错误: " . $e->getMessage() . PHP_EOL;
            throw $e;
        }
    }
}
```

### 任务序列化

任务数据会被序列化存储，确保数据可序列化：

```php
class ComplexJob implements JobHandlerInterface
{
    public function handle(JobInterface $job): void
    {
        $data = $job->getData();

        // 确保对象可序列化
        $user = unserialize($data['user']);

        // 处理任务
        $this->processUser($user);

        $job->ack();
    }
}

// 推送任务时确保数据可序列化
$queue->push(ComplexJob::class, [
    'user' => serialize($user),
]);
```
