# 任务组件

任务组件是一个基于共享内存的分布式任务调度系统，支持同步和异步任务执行、任务优先级、任务状态管理等功能。

## 安装与配置

### 安装

```bash
composer require larmias/task
```

### 配置

```php
// config/task.php
return [
    'host' => '127.0.0.1',
    'port' => 2000,
    'password' => null,
];
```

## 基本概念

### 任务组件架构

任务组件由以下核心组件组成：

1. **Task**：任务类，封装任务处理器和参数
2. **TaskExecutor**：任务执行器，负责发布和执行任务
3. **TaskWorker**：任务工作进程，负责消费和执行任务
4. **TaskStore**：任务存储，管理任务队列和 Worker 状态
5. **Connection**：客户端连接，处理与服务端的通信
6. **SyncWait**：同步等待器，处理同步任务的结果

### 任务类型

- **同步任务**：等待任务执行完成并返回结果
- **异步任务**：发布任务后立即返回，不等待执行结果

## 基本使用

### 创建任务

```php
use Larmias\Task\Task;

// 使用类方法作为任务处理器
$task = new Task([MyHandler::class, 'handle'], ['arg1', 'arg2']);

// 使用字符串作为任务处理器
$task = new Task('MyHandler@handle', ['arg1', 'arg2']);

// 使用闭包作为任务处理器
$task = new Task(function ($arg1, $arg2) {
    return $arg1 . ' ' . $arg2;
}, ['hello', 'world']);

// 设置任务优先级
$task->setPriority(10);

// 设置任务ID
$task->setId('custom-task-id');
```

### 任务处理器

任务处理器可以是类方法或闭包：

```php
class MyHandler
{
    public function handle(string $arg1, string $arg2): string
    {
        return $arg1 . ' ' . $arg2;
    }

    public function onFinish(Task $task, mixed $result): void
    {
        echo "任务完成: " . $task->getId() . ", 结果: " . $result . PHP_EOL;
    }

    public function onException(Task $task, \Throwable $exception): void
    {
        echo "任务失败: " . $task->getId() . ", 错误: " . $exception->getMessage() . PHP_EOL;
    }
}
```

### 执行同步任务

```php
use Larmias\Task\TaskExecutor;

$executor = new TaskExecutor($container, $config);

// 执行同步任务
$result = $executor->syncExecute(function ($a, $b) {
    return $a + $b;
}, [1, 2]);

echo "结果: " . $result; // 输出: 3

// 使用 Task 对象执行
$task = new Task([Calculator::class, 'add'], [5, 3]);
$result = $executor->syncTask($task);

echo "结果: " . $result; // 输出: 8
```

### 执行异步任务

```php
use Larmias\Task\TaskExecutor;

$executor = new TaskExecutor($container, $config);

// 执行异步任务
$success = $executor->execute(function ($message) {
    echo "异步任务: " . $message . PHP_EOL;
}, ['Hello, World!']);

if ($success) {
    echo "任务已发布" . PHP_EOL;
}

// 使用 Task 对象执行
$task = new Task([EmailSender::class, 'send'], ['user@example.com', 'Hello']);
$success = $executor->task($task);
```

## Worker 工作进程

### 创建 Worker

```php
use Larmias\Task\TaskWorker;

$worker = new TaskWorker($container, [
    'host' => '127.0.0.1',
    'port' => 2000,
    'password' => null,
]);

// 设置 Worker 名称
$worker->setName('worker-1');

// 启动 Worker
$worker->run();
```

### Worker 状态

Worker 有以下状态：

- **IDLE**：空闲状态，等待任务
- **RUNNING**：正在执行任务

```php
use Larmias\Task\Enum\WorkerStatus;

// 获取 Worker 状态
$status = $worker->status();

if ($status === WorkerStatus::IDLE) {
    echo "Worker 空闲" . PHP_EOL;
} elseif ($status === WorkerStatus::RUNNING) {
    echo "Worker 正在执行任务" . PHP_EOL;
}
```

### Worker 生命周期

```php
class MyHandler
{
    public function handle(array $data): mixed
    {
        // 处理任务逻辑
        return $this->process($data);
    }

    // 任务完成时调用
    public function onFinish(Task $task, mixed $result): void
    {
        echo "任务 {$task->getId()} 完成，结果: " . var_export($result, true) . PHP_EOL;
    }

    // 任务异常时调用
    public function onException(Task $task, \Throwable $exception): void
    {
        echo "任务 {$task->getId()} 异常: " . $exception->getMessage() . PHP_EOL;
    }
}
```

## 任务存储

### 任务队列管理

```php
use Larmias\Task\Store\TaskStore;

$store = new TaskStore();

// 发布任务
$task = new Task([Handler::class, 'handle'], ['data']);
$store->publish($task, $connectionId);

// 获取任务
$data = $store->pop();
if ($data) {
    $task = $data['task'];
    $publisherId = $data['id'];
}

// 检查队列是否为空
if ($store->isEmpty()) {
    echo "队列为空" . PHP_EOL;
}

// 获取队列长度
$count = $store->count();
echo "队列长度: " . $count . PHP_EOL;
```

### Worker 管理

```php
// Worker 订阅
$store->subscribe($connectionId, 'worker-1');

// 获取 Worker 信息
$info = $store->getInfo($connectionId);
echo "Worker 名称: " . $info['name'] . PHP_EOL;
echo "Worker 状态: " . $info['status'] . PHP_EOL;

// 设置 Worker 信息
$store->setInfo($connectionId, 'status', WorkerStatus::RUNNING);

// 获取在线 Worker 列表
$workers = $store->online();
foreach ($workers as $id => $info) {
    echo "Worker {$id}: {$info['name']}" . PHP_EOL;
}

// Worker 离线
$store->leave($connectionId);
```

### 任务跟踪

```php
// 任务开始
$store->taskPush($taskId, $publisherId);

// 任务完成
$publisherId = $store->taskFinish($taskId);
if ($publisherId) {
    echo "任务 {$taskId} 完成，发布者: {$publisherId}" . PHP_EOL;
}

// 清理 Worker 的任务
$store->taskClear($connectionId);
```

## 任务序列化

### 序列化任务

```php
use Larmias\Task\Task;

$task = new Task(function ($message) {
    return "Processed: " . $message;
}, ['Hello']);

// 序列化任务
$data = $task->jsonSerialize();
$json = json_encode($data);

// 反序列化任务
$parsedTask = Task::parse($data);
```

### 支持的处理器类型

```php
// 字符串类型
$task = new Task('MyHandler@handle', ['arg1']);

// 数组类型
$task = new Task([MyHandler::class, 'handle'], ['arg1']);

// 闭包类型
$task = new Task(function ($arg1) {
    return $arg1;
}, ['arg1']);
```

## 实际应用

### 异步邮件发送

```php
class EmailService
{
    public function __construct(
        protected TaskExecutor $executor,
    ) {
    }

    public function sendEmailAsync(string $to, string $subject, string $content): bool
    {
        return $this->executor->execute([EmailHandler::class, 'handle'], [
            'to' => $to,
            'subject' => $subject,
            'content' => $content,
        ]);
    }
}

class EmailHandler
{
    public function handle(array $data): void
    {
        $this->send($data['to'], $data['subject'], $data['content']);
    }

    protected function send(string $to, string $subject, string $content): void
    {
        // 实际的邮件发送逻辑
        echo "发送邮件到: {$to}, 主题: {$subject}" . PHP_EOL;
    }
}
```

### 数据处理任务

```php
class DataProcessor
{
    public function __construct(
        protected TaskExecutor $executor,
    ) {
    }

    public function processDataAsync(array $data): mixed
    {
        return $this->executor->syncExecute([DataHandler::class, 'process'], [$data]);
    }
}

class DataHandler
{
    public function process(array $data): array
    {
        // 数据处理逻辑
        $result = [];
        foreach ($data as $item) {
            $result[] = $this->transform($item);
        }
        return $result;
    }

    protected function transform(array $item): array
    {
        // 数据转换逻辑
        return [
            'id' => $item['id'],
            'name' => strtoupper($item['name']),
        ];
    }
}
```

### 批量任务处理

```php
class BatchProcessor
{
    public function __construct(
        protected TaskExecutor $executor,
    ) {
    }

    public function processBatch(array $items): array
    {
        $results = [];
        foreach ($items as $item) {
            $task = new Task([ItemHandler::class, 'handle'], [$item]);
            $result = $this->executor->syncTask($task);
            $results[] = $result;
        }
        return $results;
    }
}

class ItemHandler
{
    public function handle(array $item): mixed
    {
        // 处理单个项目
        return $this->process($item);
    }

    protected function process(array $item): mixed
    {
        // 处理逻辑
        return $item;
    }
}
```

### 定时任务

```php
class ScheduledTaskService
{
    public function __construct(
        protected TaskExecutor $executor,
    ) {
    }

    public function scheduleDailyReport(): void
    {
        $this->executor->execute([ReportHandler::class, 'generateDailyReport'], [
            'date' => date('Y-m-d'),
        ]);
    }

    public function scheduleHourlyCleanup(): void
    {
        $this->executor->execute([CleanupHandler::class, 'cleanup'], [
            'type' => 'hourly',
        ]);
    }
}

class ReportHandler
{
    public function generateDailyReport(array $data): void
    {
        echo "生成日报: " . $data['date'] . PHP_EOL;
    }
}

class CleanupHandler
{
    public function cleanup(array $data): void
    {
        echo "清理任务: " . $data['type'] . PHP_EOL;
    }
}
```

## 总结

任务组件提供了一个强大的分布式任务调度系统，支持同步和异步任务执行、任务优先级管理、Worker 工作进程管理等功能。通过合理使用这些功能，可以构建高效的任务处理系统。
