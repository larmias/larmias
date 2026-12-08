# 日志

`larmias/log` 提供 PSR-3 兼容的日志系统：多通道、多处理器、可配置格式化器，写入时触发事件。

## 安装与配置

```bash
composer require larmias/log
```

发布配置为 `config/logger.php`：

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

- `channels.{name}.handler` 是 `handlers` 里的**键名**（如 `stdout`），可传数组指定多个处理器；`channels.{name}.formatter` 同理指向 `formatters` 里的键；
- `handlers.{key}.handler` / `formatters.{key}.handler` 才是具体类名，其余配置项会传给对应构造函数；
- 所有配置位于 `config('logger.*')` 下；
- `level_channels` 把级别映射到通道：按 `level_channels.{level}` 选通道，未配置时用 `default`；
- 通道可用 `level` 单独限定允许的级别，未设置时取全局 `level`；为空表示不限制。

`FileHandler` 支持 `path`（默认系统临时目录）、`file_size`、`single`、`max_files`、`apart_level` 等配置。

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

门面访问的是 `LoggerManager`。未定义的方法（如 `Logger::custom(...)`）会作为自定义级别记录。

### 通过容器

```php
use Larmias\Contracts\LoggerInterface;
use Psr\Log\LoggerInterface as PsrLoggerInterface;

/** @var LoggerInterface $logger */
$logger = $container->get(LoggerInterface::class);
$logger->info('hello');
```

服务提供者把 `LoggerInterface` 绑定到 `LoggerFactory::make()` 的结果（一个 `Channel` 实例），并把 PSR-3 的 `Psr\Log\LoggerInterface` 也指向它。

### 通道

```php
use Larmias\Contracts\LoggerInterface;

/** @var \Larmias\Log\LoggerManager $logger */
$logger = $container->get(LoggerInterface::class);

// 以下为 LoggerManager 提供的方法
$manager = $container->make(\Larmias\Log\LoggerManager::class);
$manager->channel('file')->info('写文件');
$manager->save('file');   // 保存指定通道
$manager->save();         // 保存所有通道
```

`channel(?string $name = null): Channel` 按配置获取通道并缓存，未指定名称时用 `default`。`record(message, level, context)` 写日志，`write(message, level, context)` 立即写入。

::: warning save() 的可用性
`save()` 定义在 `LoggerManager` 上，`Channel` 没有该方法。若从容器取到的 `LoggerInterface` 实际是 `Channel`，调用 `save()` 会触发 `__call()` 被当作一条日志级别为 `save` 的记录。需要 `save()` 请显式使用 `LoggerManager`。
:::

## 日志级别

`Larmias\Log\LoggerLevel` 继承 PSR-3 `LogLevel`，额外定义 `SQL = 'sql'`。对应便捷方法为 `Logger::sql()` / `LoggerManager::sql()`。

## 自定义处理器

实现 `Larmias\Log\Contracts\LoggerHandlerInterface`：

```php
use Larmias\Log\Contracts\LoggerHandlerInterface;

class RemoteHandler implements LoggerHandlerInterface
{
    public function __construct(array $config = [])
    {
        // $config 来自 handlers.{key} 配置，含 handler 键
    }

    public function save(array $logs): bool
    {
        // $logs 按级别分组：['error' => [['message' => ..., 'level' => ..., 'context' => ..., 'content' => ...], ...]]
        return true;
    }
}
```

注册到配置：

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

通道写入日志时派发 `Larmias\Log\Events\LogWrite`，公开属性为：

- `name`：通道名；
- `logs`：按级别分组的日志数组，每条含 `message`、`level`、`context`、`content`（格式化后的文本）。

```php
use Larmias\Log\Events\LogWrite;

$listenerProvider->listen(LogWrite::class, function (LogWrite $event) {
    // $event->name、$event->logs
});
```

事件通过 `EventDispatcherInterface` 派发；`LoggerManager` 构造函数的第三个参数为 `Psr\EventDispatcher\EventDispatcherInterface`，未注入时不派发事件。
