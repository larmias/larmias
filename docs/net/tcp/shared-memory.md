# 共享内存服务端

共享内存服务端是一个基于 TCP 协议的高性能内存存储服务，提供队列、频道、字符串等数据结构的存储和操作功能。

## 主要特性

- 基于 TCP 协议的内存存储
- 支持多种数据结构（队列、频道、字符串）
- 连接管理和认证
- 定时任务支持
- 命令执行器
- 锁机制
- 日志记录
- 上下文管理

## 基本概念

### 服务端架构

服务端由以下核心组件组成：

1. **Server**：服务端主类，处理 TCP 连接
2. **CommandExecutor**：命令执行器，解析和执行客户端命令
3. **Auth**：认证管理器，处理客户端认证
4. **Store**：存储管理器，管理队列、频道、字符串等数据结构
5. **ConnectionManager**：连接管理器，管理客户端连接
6. **Locker**：锁管理器，提供并发控制

### 数据结构

服务端支持以下数据结构：

- **Queue（队列）**：先进先出的消息队列
- **Channel（频道）**：发布/订阅模式的频道
- **Str（字符串）**：键值对存储

## 基本使用

### 创建服务端

```php
use Larmias\SharedMemory\Server;
use Larmias\Contracts\ContainerInterface;

$container = app();

$server = new Server(
    $container,
    $commandExecutor,
    $auth,
    $timer,
    $context,
    $locker,
);
```

### 注册 TCP 服务器

```php
use Larmias\Engine\WorkerConfig;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\Constants\Event;

$workerConfig = WorkerConfig::build([
    'name' => 'shared-memory',
    'type' => WorkerType::TCP_SERVER,
    'host' => '0.0.0.0',
    'port' => 2000,
    'settings' => [
        'worker_num' => 1,
        'enable_coroutine' => true,
    ],
    'callbacks' => [
        Event::ON_WORKER_START => [Server::class, 'onWorkerStart'],
        Event::ON_CONNECT => [Server::class, 'onConnect'],
        Event::ON_RECEIVE => [Server::class, 'onReceive'],
        Event::ON_CLOSE => [Server::class, 'onClose'],
    ],
]);

$kernel->addWorker($workerConfig);
```

## 数据存储

### 队列操作

```php
use Larmias\SharedMemory\Store\Queue;

$queue = new Queue();

// 入队
$queue->enqueue('task_queue', 'task_data');

// 出队
$data = $queue->dequeue('task_queue');

// 检查是否为空
$isEmpty = $queue->isEmpty('task_queue');

// 获取队列长度
$count = $queue->count('task_queue');

// 添加消费者
$queue->addConsumer('task_queue', $connectionId);

// 删除消费者
$queue->delConsumer('task_queue', $connectionId);

// 消费者调度
$consumerId = $queue->dispatchConsumer('task_queue');
```

### 频道操作

```php
use Larmias\SharedMemory\Store\Channel;

$channel = new Channel();

// 订阅频道
$channels = $channel->subscribe(['news', 'updates'], $connectionId);

// 取消订阅
$channels = $channel->unsubscribe(['news'], $connectionId);

// 发布消息
$subscribers = $channel->publish(['news'], 'message');

// 获取订阅的频道
$channels = $channel->channels($connectionId);

// 取消所有订阅
$channel->unsubscribeAll($connectionId);
```

### 字符串操作

```php
use Larmias\SharedMemory\Store\Str;

$str = new Str();

// 设置值
$str->set('key', 'value');

// 获取值
$value = $str->get('key');

// 删除键
$str->del('key');

// 检查键是否存在
$exists = $str->exists('key');

// 自增
$value = $str->incr('counter', 1);

// 自减
$value = $str->decr('counter', 1);

// 清空所有数据
$str->clear();

// 获取键数量
$count = $str->count();
```

## 锁机制

### 尝试获取锁

```php
$this->locker->tryLock(function () {
    // 执行需要锁保护的操作
});
```

## 日志记录

### 记录日志

```php
$this->logger->trace('#' . $connection->getId() . " Connected", 'info');
$this->logger->trace($message, 'error');
```

## 异常处理

### 处理异常

```php
protected function handleException(ConnectionInterface $connection, Throwable $e): void
{
    $message = format_exception($e);
    $sendMessage = Result::build($e->getMessage(), false);
    $connection->send($sendMessage);
    if ($e instanceof AuthenticateException) {
        $connection->close();
    }
    $this->logger->trace($message, 'error');
}
```

## 定时任务

### 设置定时器

```php
$this->timer->tick($worker->getSettings('tick_interval', 1000), function () use ($worker) {
    $this->locker->tryLock(fn() => $this->triggerCommand('onTick', [$worker]));
});
```

### 触发命令

```php
protected function triggerCommand(string $method, array $args = []): void
{
    foreach ($this->executor->getCommands() as $command) {
        if (method_exists($command, $method)) {
            call_user_func_array([$command, $method], $args);
        }
    }
}
```

## 实际应用

### 任务队列服务

```php
namespace App\Services;

use Larmias\SharedMemory\Server;

class TaskQueueService
{
    public function __construct(
        protected Server $server,
    ) {
    }

    public function addTask(string $taskData): bool
    {
        $queue = $this->server->getStore()->getQueue();
        return $queue->enqueue('tasks', $taskData);
    }

    public function getTask(): ?string
    {
        $queue = $this->server->getStore()->getQueue();
        return $queue->dequeue('tasks');
    }
}
```

### 消息推送服务

```php
namespace App\Services;

use Larmias\SharedMemory\Server;

class MessagePushService
{
    public function __construct(
        protected Server $server,
    ) {
    }

    public function pushMessage(string $channel, string $message): void
    {
        $channelStore = $this->server->getStore()->getChannel();
        $channelStore->publish([$channel], $message);
    }

    public function subscribe(string $channel, int $connectionId): array
    {
        $channelStore = $this->server->getStore()->getChannel();
        return $channelStore->subscribe($channel, $connectionId);
    }
}
```

### 缓存服务

```php
namespace App\Services;

use Larmias\SharedMemory\Server;

class CacheService
{
    public function __construct(
        protected Server $server,
    ) {
    }

    public function set(string $key, string $value): bool
    {
        $str = $this->server->getStore()->getStr();
        return $str->set($key, $value);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $str = $this->server->getStore()->getStr();
        return $str->get($key) ?? $default;
    }

    public function delete(string $key): bool
    {
        $str = $this->server->getStore()->getStr();
        return $str->del($key);
    }
}
```