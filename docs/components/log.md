# 日志

`larmias/log` 提供 PSR-3 兼容的日志系统：多通道、多处理器、可配置格式化器，写入时触发事件。

## 安装与配置

```bash
composer require larmias/log
```

发布配置为 `config/logger.php`（`LogServiceProvider::boot()` 注册发布），模板如下：

```php
use function Larmias\Support\env;

return [
    'default' => env('LOG_CHANNEL', 'stdout'),   // 默认通道名
    'level_channels' => [],                      // 级别 → 通道名映射
    'level' => [],                               // 全局允许的级别
    'channels' => [
        'stdout' => [
            'handler' => 'stdout',               // handlers 中的键，可为数组
            'formatter' => 'default',            // formatters 中的键
        ],
        'file' => [
            'handler' => 'file',
            'formatter' => 'default',
        ],
    ],
    'handlers' => [
        'stdout' => [
            'handler' => \Larmias\Log\Handler\StdoutHandler::class,
        ],
        'file' => [
            'handler' => \Larmias\Log\Handler\FileHandler::class,
        ],
    ],
    'formatters' => [
        'default' => [
            'handler' => \Larmias\Log\Formatter\LineFormatter::class,
        ],
    ],
];
```

配置结构要点：

- `channels.{name}.handler` 存的是 **`handlers` 里的键名**（如 `stdout`），不是类名；可传数组指定多个处理器；
- `channels.{name}.formatter` 同理指向 `formatters` 里的键；
- `handlers.{key}.handler` / `formatters.{key}.handler` 才是具体的类名，构造时按 `['config' => 该项配置]` 注入；
- `LoggerManager::getConfig()` 读取的前缀是 `logger.`，即所有配置都在 `config('logger.*')` 下；
- `level_channels` 把级别映射到通道：`record()` 时按 `level_channels.{level}` 选通道，未配置则通道名为 `null`（回落到 `default`）。

`FileHandler` 支持 `path`、`file_size`、`single`、`max_files`、`apart_level` 等配置。

## 记录日志

### 通过 Facade

```php
use Larmias\Log\Facade\Logger;

Logger::emergency('系统不可用');
Logger::alert('需立即处理');
Logger::critical('组件不可用');
Logger::error('运行错误', ['user_id' => 123]);
Logger::warning('警告', ['method' => 'oldApi']);
Logger::notice('重要事件');
Logger::info('注册成功', ['email' => 'a@b.com']);
Logger::debug('调试信息');
Logger::sql('SELECT * FROM users', ['bindings' => [1]]);

Logger::log('custom', '自定义级别', ['data' => 'value']);
```

`Facade\Logger` 继承 `AbstractFacade`，`getFacadeAccessor()` 返回 `LoggerInterface`（容器绑定见下），所有级别方法经 `__callStatic` 转发。未定义的级别方法（如 `Logger::custom(...)`）会走 `LoggerManager::__call()` → `log()`。

### 通过容器

```php
use Larmias\Contracts\LoggerInterface;
use Psr\Log\LoggerInterface as PsrLoggerInterface;

/** @var LoggerInterface $logger */
$logger = $container->get(LoggerInterface::class);
$logger->info('hello');
```

服务提供者把 `LoggerInterface` 绑定到 `LoggerFactory::make()` 的结果，并把 PSR-3 的 `Psr\Log\LoggerInterface` 也指向它。`LoggerManager` 实现了 `LoggerInterface`，是实际入口。

### 通道

```php
use Larmias\Contracts\LoggerInterface;

/** @var \Larmias\Log\LoggerManager $logger */
$logger = $container->get(LoggerInterface::class);

$logger->info('默认通道');
$logger->channel('file')->info('写文件');
$logger->channel('stdout')->info('写标准输出');

$logger->save();          // 保存所有已创建的通道
$logger->save('file');    // 只保存指定通道
```

`channel(?string $name = null): Channel` 按配置懒加载通道并缓存。

### 写入流程

- `record(message, level, context)` 把日志追加到通道内存缓冲（返回 bool）；`write()` 与之类似但立即落盘；
- `save()` 触发处理器持久化；
- 通道配置了 `level` 时，不在允许列表中的级别会被忽略。

## 日志级别

`Larmias\Log\LoggerLevel` 定义 PSR-3 之外的一个常量：`SQL = 'sql'`。`Logger::sql()` / `LoggerManager::sql()` 是便捷方法。

## 自定义处理器

实现 `Larmias\Log\Contracts\LoggerHandlerInterface`：

```php
use Larmias\Log\Contracts\LoggerHandlerInterface;

class RemoteHandler implements LoggerHandlerInterface
{
    public function __construct(array $config = [])
    {
        // $config 来自 handlers.{key} 配置
    }

    public function save(array $logs): bool
    {
        // $logs 是按级别分组的日志条目
        foreach ($logs as $level => $entries) {
            foreach ($entries as $entry) {
                // $entry['message'] / $entry['context'] ...
            }
        }
        return true;
    }
}
```

然后注册到配置：

```php
'handlers' => [
    'remote' => [
        'handler' => RemoteHandler::class,
        'api_url' => 'https://log-service.example.com/api/logs',
    ],
],
'channels' => [
    'remote' => ['handler' => 'remote', 'formatter' => 'default'],
],
```

## 自定义格式化器

实现 `Larmias\Log\Contracts\FormatterInterface`：

```php
use Larmias\Log\Contracts\FormatterInterface;

class JsonFormatter implements FormatterInterface
{
    public function __construct(array $config = [])
    {
    }

    public function format(
        string|\Stringable $message,
        string $channel,
        string $level,
        array $context = []
    ): string {
        return json_encode([
            'message' => (string)$message,
            'channel' => $channel,
            'level' => $level,
            'context' => $context,
            'datetime' => date('c'),
        ], JSON_UNESCAPED_UNICODE) . PHP_EOL;
    }
}
```

内置的 `LineFormatter` 支持 `format` 与 `date_format` 配置（默认 `Y-m-d H:i:s`），默认模板为 `[{datetime}][{channel}.{level}] {message} {context}`。

## 日志事件

通道写入日志时会派发 `Larmias\Log\Events\LogWrite`，其公开属性为：

- `name`：通道名；
- `logs`：按级别分组的日志数组。

```php
use Larmias\Log\Events\LogWrite;

// 事件由 EventDispatcherInterface::dispatch() 派发，监听器通过 ListenerProvider 注册
$listenerProvider->listen(LogWrite::class, function (LogWrite $event) {
    // $event->name、$event->logs
});
```

`Channel::save()` 在有日志时调用 `$eventDispatcher->dispatch(new LogWrite(...))`，再逐个调用处理器 `save()`。`LoggerManager` 构造函数的第三个参数是 PSR-3 的 `Psr\EventDispatcher\EventDispatcherInterface`，未注入时不派发事件。
