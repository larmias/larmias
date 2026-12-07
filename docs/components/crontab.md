# 定时任务

定时任务组件提供了基于 cron 表达式的任务调度功能，支持多种执行方式、任务互斥、单机执行等特性。


## 安装与配置

### 安装

```bash
composer require larmias/crontab
```

配置文件 `config/crontab.php`：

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

## 基本概念

### Cron 表达式

Cron 表达式由 6 个字段组成，分别表示：

```
*    *    *    *    *    *
-    -    -    -    -    -
|    |    |    |    |    |
|    |    |    |    |    +----- 星期几 (0 - 6) (周日=0)
|    |    |    |    +---------- 月份 (1 - 12)
|    |    |    +--------------- 日期 (1 - 31)
|    |    +---------------------- 小时 (0 - 23)
|    +----------------------------- 分钟 (0 - 59)
+---------------------------------- 秒 (0 - 59)
```

### 字段说明

- `*`：匹配所有值
- `,`：分隔列表，如 `1,2,3`
- `-`：范围，如 `1-5`
- `/`：步长，如 `*/5` 表示每 5 个单位
- 组合使用：`1-10/2` 表示 1 到 10 之间每 2 个单位

### 常用示例

```php
// 每分钟执行
'* * * * *'

// 每 5 分钟执行
'*/5 * * * *'

// 每小时执行
'0 * * * *'

// 每天凌晨 1 点执行
'0 1 * * *'

// 每周一上午 9 点执行
'0 9 * * 1'

// 每月 1 号凌晨执行
'0 0 1 * *'

// 工作日上午 9 点执行
'0 9 * * 1-5'

// 每 10 秒执行一次
'*/10 * * * * *'
```

## 基本使用

### 创建定时任务

```php
use Larmias\Crontab\Crontab;

// 使用闭包
$crontab = new Crontab(
    '*/5 * * * *',
    function () {
        echo "任务执行时间: " . date('Y-m-d H:i:s') . PHP_EOL;
    },
    'test-task'
);

// 使用类方法
$crontab = new Crontab(
    '*/5 * * * *',
    [TaskHandler::class, 'handle'],
    'test-task'
);
```

### 任务处理器

```php
class TaskHandler
{
    public function handle()
    {
        echo "任务执行时间: " . date('Y-m-d H:i:s') . PHP_EOL;
    }

    // 任务完成回调
    public function onFinish(Crontab $crontab, mixed $result)
    {
        echo "任务 {$crontab->getName()} 执行完成" . PHP_EOL;
    }

    // 任务异常回调
    public function onException(Crontab $crontab, Throwable $exception)
    {
        echo "任务 {$crontab->getName()} 执行异常: " . $exception->getMessage() . PHP_EOL;
    }
}
```

### 使用调度器

```php
use Larmias\Crontab\Scheduler;
use Larmias\Crontab\Crontab;

$scheduler = new Scheduler($parser, $executor);

// 添加单个任务
$scheduler->add(new Crontab('*/5 * * * *', function () {
    echo "每 5 分钟执行" . PHP_EOL;
}, 'task1'));

// 批量添加任务
$scheduler->batch([
    new Crontab('*/10 * * * *', function () {
        echo "每 10 分钟执行" . PHP_EOL;
    }, 'task2'),
    new Crontab('0 * * * *', function () {
        echo "每小时执行" . PHP_EOL;
    }, 'task3'),
]);

// 运行调度器
$scheduler->run();
```

## 任务配置

### 基本配置

```php
use Larmias\Crontab\Crontab;

$crontab = new Crontab('*/5 * * * *', function () {
    echo "任务执行" . PHP_EOL;
}, 'test-task');

// 设置任务名称
$crontab->setName('custom-task');

// 设置 cron 表达式
$crontab->setRule('*/10 * * * *');

// 设置任务处理器
$crontab->setHandler([TaskHandler::class, 'handle']);

// 设置执行时间
$crontab->setExecuteTime(time());

// 启用/禁用任务
$crontab->setEnable(true);
```

### 任务互斥

```php
// 设置为单例模式（同一时间只能有一个实例运行）
$crontab->setSingleton(true);

// 设置互斥锁名称
$crontab->setMutexName('mutex:custom-task');

// 设置互斥锁过期时间（秒）
$crontab->setMutexExpires(3600);
```

### 单机执行

```php
// 设置为单机执行（多台服务器时只有一台执行）
$crontab->setOnOneServer(true);
```

## 任务执行

### Worker 模式执行

```php
use Larmias\Crontab\Executor\WorkerExecutor;

$executor = new WorkerExecutor($container, $lockerFactory, $timer);

$crontab = new Crontab('*/5 * * * *', function () {
    echo "任务执行" . PHP_EOL;
}, 'test-task');

$executor->execute($crontab);
```

### 任务进程

```php
use Larmias\Crontab\Process\CrontabProcess;

$crontabProcess = new CrontabProcess($scheduler, $config);

// 在工作进程中运行
$worker->onWorkerHandle(function () use ($crontabProcess) {
    $crontabProcess->onWorkerHandle($worker);
});
```

## 高级特性

### 任务互斥锁

任务互斥锁确保同一时间只有一个任务实例在运行：

```php
use Larmias\Crontab\Crontab;

$crontab = new Crontab('*/5 * * * *', function () {
    sleep(10);
    echo "任务执行" . PHP_EOL;
}, 'test-task');

// 启用单例模式
$crontab->setSingleton(true);

// 设置互斥锁过期时间
$crontab->setMutexExpires(300);
```

### 单机执行

在多台服务器部署时，确保只有一个服务器执行任务：

```php
$crontab = new Crontab('*/5 * * * *', function () {
    echo "只有一台服务器会执行这个任务" . PHP_EOL;
}, 'test-task');

// 启用单机执行
$crontab->setOnOneServer(true);
```

### 任务完成回调

```php
class TaskHandler
{
    public function handle()
    {
        return "任务执行结果";
    }

    public function onFinish(Crontab $crontab, mixed $result)
    {
        echo "任务 {$crontab->getName()} 执行完成，结果: {$result}" . PHP_EOL;
    }
}
```

### 任务异常处理

```php
class TaskHandler
{
    public function handle()
    {
        throw new Exception("任务执行失败");
    }

    public function onException(Crontab $crontab, Throwable $exception)
    {
        echo "任务 {$crontab->getName()} 执行异常: {$exception->getMessage()}" . PHP_EOL;
    }
}
```