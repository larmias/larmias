# 共享内存客户端

共享内存客户端用于连接到共享内存服务端，提供队列、频道、字符串等数据结构的操作功能。

## 主要特性

- TCP 连接管理
- 连接池支持
- 自动重连
- 心跳检测
- 认证支持
- 多数据库选择
- 协程支持
- 异步命令支持

## 基本概念

### 客户端架构

客户端由以下核心组件组成：

1. **Client**：客户端主类，提供统一的操作接口
2. **Connection**：连接类，处理与服务端的通信
3. **ClientFactory**：客户端工厂，创建连接实例
4. **ClientPool**：连接池，管理多个连接
5. **ClientConnection**：池连接，包装连接对象

### 数据结构

客户端支持以下数据结构：

- **Queue（队列）**：先进先出的消息队列
- **Channel（频道）**：发布/订阅模式的频道
- **Str（字符串）**：键值对存储

## 基本使用

### 创建客户端

```php
use Larmias\SharedMemory\Client;
use Larmias\SharedMemory\Client\ClientFactory;
use Larmias\Contracts\ContainerInterface;

$container = app();

$clientFactory = $container->get(ClientFactory::class);

$client = new Client($clientFactory);
```

### 使用配置文件

```php
// config/shared_memory.php
return [
    'client' => [
        'host' => '127.0.0.1',
        'port' => 2000,
        'timeout' => 3,
        'password' => '',
        'select' => 'default',
        'async' => false,
        'ping_interval' => 30000,
        'auto_connect' => true,
        'break_reconnect' => true,
        'pool' => [
            'min_active' => 1,
            'max_active' => 10,
        ],
    ],
];
```

### 连接服务端

```php
use Larmias\SharedMemory\Client\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);

$client = $clientFactory->make();

// 连接服务端
$client->connect();
```

### 认证

```php
// 使用密码认证
$client->auth('your_password');
```

### 选择数据库

```php
// 选择数据库
$client->select('database_name');
```

## 连接管理

### 基本连接

```php
use Larmias\SharedMemory\Client\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);

$client = $clientFactory->make();

// 连接
$client->connect();

// 检查连接状态
if ($client->isConnected()) {
    echo "Connected\n";
}

// 关闭连接
$client->close();
```

### 连接池

```php
use Larmias\SharedMemory\Client\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);

// 创建代理连接（使用连接池）
$client = $clientFactory->makeProxy();

// 使用连接池
$client->set('key', 'value');
```

### 心跳检测

```php
// 发送心跳
if ($client->ping()) {
    echo "Server is alive\n";
}
```

## 字符串操作

### 基本操作

```php
// 设置值
$client->set('name', 'Larmias');

// 获取值
$name = $client->get('name');
echo $name; // 输出: Larmias

// 获取值（带默认值）
$value = $client->get('nonexistent', 'default');
echo $value; // 输出: default

// 删除键
$client->del('name');

// 检查键是否存在
if ($client->exists('name')) {
    echo "Key exists\n";
}
```

### 数值操作

```php
// 自增
$counter = $client->incr('counter', 1);
echo $counter; // 输出: 1

$counter = $client->incr('counter', 5);
echo $counter; // 输出: 6

// 自减
$counter = $client->decr('counter', 2);
echo $counter; // 输出: 4
```

### 批量操作

```php
// 清空所有数据
$client->clear();

// 获取键数量
$count = $client->count();
echo $count;
```

## 队列操作

### 基本操作

```php
// 入队
$client->enqueue('task_queue', 'task_1');
$client->enqueue('task_queue', 'task_2');

// 出队
$task = $client->dequeue('task_queue');
echo $task; // 输出: task_1

// 检查是否为空
$isEmpty = $client->qeIsEmpty('task_queue');
echo $isEmpty ? 'Empty' : 'Not empty';

// 获取队列长度
$count = $client->qeCount('task_queue');
echo $count;
```

### 消费者操作

```php
use Larmias\SharedMemory\Client\Queue;

$queue = new Queue($clientFactory);

// 添加消费者
$queue->addConsumer('task_queue', function ($data) {
    echo "Received task: {$data}\n";
});

// 删除消费者
$queue->delConsumer('task_queue');

// 检查消费者
if ($queue->hasConsumer('task_queue')) {
    echo "Consumer exists\n";
}
```

## 频道操作

### 基本操作

```php
// 发布消息
$client->publish('news', 'Hello, World!');
$client->publish(['news', 'updates'], 'New update available');
```

### 订阅操作

```php
use Larmias\SharedMemory\Client\Channel;

$channel = new Channel($clientFactory);

// 订阅频道
$channel->subscribe('news', function ($message) {
    echo "Received news: {$message}\n";
});

// 订阅多个频道
$channel->subscribe(['news', 'updates'], function ($message) {
    echo "Received message: {$message}\n";
});

// 取消订阅
$channel->unsubscribe('news');

// 获取订阅的频道
$channel->channels(function ($channels) {
    print_r($channels);
});

// 取消所有订阅
$channel->unsubscribeAll();
```

## 命令执行

### 发送命令

```php
// 发送命令
$client->sendCommand('str:set', ['key', 'value']);

// 读取响应
$result = $client->read();
if ($result && $result->success) {
    echo "Command executed successfully\n";
}
```

### 执行命令

```php
// 执行命令并获取结果
$result = $client->command('str:get', ['key']);
if ($result && $result->success) {
    echo $result->data;
}
```

## 异步操作

### 异步命令

```php
use Larmias\SharedMemory\Client\Queue;

$queue = new Queue($clientFactory);

// 异步消费
$queue->addConsumer('task_queue', function ($data) {
    echo "Async received: {$data}\n";
});
```

## 连接池配置

### 基本配置

```php
// config/shared_memory.php
return [
    'client' => [
        'pool' => [
            'min_active' => 1,
            'max_active' => 10,
            'max_wait_time' => 5,
            'max_idle_time' => 60,
            'reconnect' => true,
        ],
    ],
];
```

### 使用连接池

```php
use Larmias\SharedMemory\Client\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);

// 创建代理连接（自动使用连接池）
$client = $clientFactory->makeProxy();

// 执行操作
$client->set('key', 'value');
$value = $client->get('key');
```

## 实际应用

### 缓存服务

```php
namespace App\Services;

use Larmias\SharedMemory\Client;

class CacheService
{
    public function __construct(
        protected Client $client,
    ) {
    }

    public function set(string $key, string $value, int $ttl = 0): bool
    {
        $result = $this->client->set($key, $value);
        return $result !== false;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->client->get($key, $default);
    }

    public function delete(string $key): bool
    {
        return $this->client->del($key);
    }

    public function increment(string $key, int $step = 1): int|false
    {
        return $this->client->incr($key, $step);
    }
}
```

### 任务队列服务

```php
namespace App\Services;

use Larmias\SharedMemory\Client;

class TaskQueueService
{
    public function __construct(
        protected Client $client,
    ) {
    }

    public function push(string $queue, string $task): bool
    {
        return $this->client->enqueue($queue, $task);
    }

    public function pop(string $queue): ?string
    {
        return $this->client->dequeue($queue);
    }

    public function size(string $queue): int
    {
        return $this->client->qeCount($queue);
    }

    public function isEmpty(string $queue): bool
    {
        return $this->client->qeIsEmpty($queue);
    }
}
```

### 消息推送服务

```php
namespace App\Services;

use Larmias\SharedMemory\Client\Channel;

class MessagePushService
{
    public function __construct(
        protected Channel $channel,
    ) {
    }

    public function publish(string $channel, string $message): bool
    {
        return $this->channel->publish($channel, $message);
    }

    public function subscribe(string|array $channels, callable $callback): bool
    {
        return $this->channel->subscribe($channels, $callback);
    }

    public function unsubscribe(string|array $channels): bool
    {
        return $this->channel->unsubscribe($channels);
    }
}
```

### 计数器服务

```php
namespace App\Services;

use Larmias\SharedMemory\Client;

class CounterService
{
    public function __construct(
        protected Client $client,
    ) {
    }

    public function increment(string $key, int $step = 1): int|false
    {
        return $this->client->incr($key, $step);
    }

    public function decrement(string $key, int $step = 1): int|false
    {
        return $this->client->decr($key, $step);
    }

    public function get(string $key): int
    {
        return (int)$this->client->get($key, 0);
    }

    public function reset(string $key): bool
    {
        return $this->client->set($key, '0');
    }
}
```

### 分布式锁服务

```php
namespace App\Services;

use Larmias\SharedMemory\Client;

class LockService
{
    public function __construct(
        protected Client $client,
    ) {
    }

    public function acquire(string $key, int $timeout = 10): bool
    {
        $lockKey = "lock:{$key}";
        $result = $this->client->set($lockKey, (string)time());
        return $result !== false;
    }

    public function release(string $key): bool
    {
        $lockKey = "lock:{$key}";
        return $this->client->del($lockKey);
    }

    public function isLocked(string $key): bool
    {
        $lockKey = "lock:{$key}";
        return $this->client->exists($lockKey);
    }
}
```

## 错误处理

### 捕获异常

```php
use Larmias\SharedMemory\Exceptions\ClientException;

try {
    $client->set('key', 'value');
} catch (ClientException $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
```

### 检查连接状态

```php
if (!$client->isConnected()) {
    echo "Not connected to server\n";
    $client->connect();
}
```