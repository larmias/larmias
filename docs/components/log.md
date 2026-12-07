# 日志

Larmias 提供了强大的日志系统，支持多种日志处理器和格式化器，提供了灵活的日志记录和管理功能。

## 安装与配置

### 安装

```bash
composer require larmias/log
```

### 配置日志

```php
// config/logger.php

return [
    // 默认日志通道
    'default' => 'file',

    // 默认日志级别
    'level' => ['info', 'warning', 'error'],
    
    // 日志通道配置
    'channels' => [
        'file' => [
            'handler' => ['file'],
            'formatter' => 'line',
            'level' => ['debug', 'info', 'warning', 'error'],
        ],

        'stdout' => [
            'handler' => ['stdout'],
            'formatter' => 'line',
            'level' => ['info', 'warning', 'error'],
        ],

        'sql' => [
            'handler' => ['sql_file'],
            'formatter' => 'line',
            'level' => ['sql'],
        ],
    ],

    // 日志级别通道映射
    'level_channels' => [
        'emergency' => 'file',
        'alert' => 'file',
        'critical' => 'file',
        'error' => 'file',
        'warning' => 'file',
        'notice' => 'file',
        'info' => 'file',
        'debug' => 'file',
        'sql' => 'sql',
    ],

    // 日志处理器配置
    'handlers' => [
        'file' => [
            'handler' => \Larmias\Log\Handler\FileHandler::class,
            'path' => runtime_path('logs'),
            'file_size' => 10485760, // 10MB
            'single' => false,
            'max_files' => 30,
            'apart_level' => [],
        ],

        'sql_file' => [
            'handler' => \Larmias\Log\Handler\FileHandler::class,
            'path' => runtime_path('logs/sql'),
            'file_size' => 10485760, // 10MB
            'single' => 'sql',
            'max_files' => 30,
            'apart_level' => [],
        ],

        'stdout' => [
            'handler' => \Larmias\Log\Handler\StdoutHandler::class,
        ],
    ],

    // 日志格式化器配置
    'formatters' => [
        'line' => [
            'handler' => \Larmias\Log\Formatter\LineFormatter::class,
            'format' => '[{datetime}] {channel}.{level}: {message} {context}',
            'datetime_format' => 'Y-m-d H:i:s',
        ],
    ],
];
```

## 日志级别

### PSR-3 标准日志级别

```php
use Larmias\Log\Facade\Logger;

// 紧急情况：系统不可用
Logger::emergency('系统紧急错误', ['error_code' => 500]);

// 警报情况：必须立即采取行动
Logger::alert('数据库连接失败', ['host' => 'db.example.com']);

// 严重情况：应用组件不可用
Logger::critical('内存不足', ['available' => '128MB', 'required' => '256MB']);

// 错误情况：运行时错误，不需要立即行动
Logger::error('用户登录失败', ['user_id' => 123, 'ip' => '192.168.1.1']);

// 警告情况：异常情况，但不一定是错误
Logger::warning('使用了已废弃的API', ['method' => 'oldMethod', 'replacement' => 'newMethod']);

// 通知情况：正常但重要的事件
Logger::notice('用户登录', ['user_id' => 123, 'ip' => '192.168.1.1']);

// 信息情况：有趣的事件
Logger::info('用户注册', ['user_id' => 123, 'email' => 'user@example.com']);

// 调试情况：详细的调试信息
Logger::debug('SQL查询', ['sql' => 'SELECT * FROM users WHERE id = 1', 'time' => '0.05s']);

// SQL查询日志
Logger::sql('SELECT * FROM users WHERE id = 1', ['bindings' => [1]]);
```

### 自定义日志级别

```php
// 使用自定义日志级别
Logger::log('custom', '自定义日志级别', ['data' => 'value']);

// 通过魔术方法调用
Logger::custom('自定义日志级别', ['data' => 'value']);
```

## 日志通道

### 使用不同通道

```php
use Larmias\Log\LoggerManager;

$loggerManager = new LoggerManager($container, $config, $eventDispatcher);

// 使用默认通道
$loggerManager->info('默认通道日志');

// 使用文件通道
$fileLogger = $loggerManager->channel('file');
$fileLogger->info('文件通道日志');

// 使用标准输出通道
$stdoutLogger = $loggerManager->channel('stdout');
$stdoutLogger->info('标准输出通道日志');

// 使用SQL通道
$sqlLogger = $loggerManager->channel('sql');
$sqlLogger->sql('SELECT * FROM users');
```

## 日志处理器

### 自定义处理器

```php
use Larmias\Log\Contracts\LoggerHandlerInterface;

class CustomHandler implements LoggerHandlerInterface
{
    public function __construct(array $config = [])
    {
        // 初始化处理器
    }

    public function save(array $logs): bool
    {
        // 处理日志
        foreach ($logs as $level => $entries) {
            foreach ($entries as $entry) {
                // 自定义处理逻辑
                $this->sendToRemoteService($entry['message'], $level, $entry['context']);
            }
        }

        return true;
    }

    protected function sendToRemoteService(string $message, string $level, array $context): void
    {
        // 发送到远程服务
        $data = [
            'message' => $message,
            'level' => $level,
            'context' => $context,
            'timestamp' => time(),
        ];

        // 使用HTTP API发送日志
        file_get_contents('https://log-service.example.com/api/logs', false, stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => 'Content-Type: application/json',
                'content' => json_encode($data),
            ],
        ]));
    }
}

// 在配置中使用自定义处理器
'handlers' => [
    'custom' => [
        'handler' => CustomHandler::class,
        'api_url' => 'https://log-service.example.com/api/logs',
        'api_key' => 'your-api-key',
    ],
],
```

## 日志格式化器

### 自定义格式化器

```php
use Larmias\Log\Contracts\FormatterInterface;

class JsonFormatter implements FormatterInterface
{
    public function __construct(array $config = [])
    {
        // 初始化格式化器
    }

    public function format(string|Stringable $message, string $channel, string $level, array $context): string
    {
        $data = [
            'timestamp' => date('c'),
            'channel' => $channel,
            'level' => $level,
            'message' => $message,
            'context' => $context,
        ];

        return json_encode($data, JSON_UNESCAPED_UNICODE) . PHP_EOL;
    }
}

// 在配置中使用自定义格式化器
'formatters' => [
    'json' => [
        'handler' => JsonFormatter::class,
        'pretty_print' => true,
    ],
],
```

## 日志事件

### 监听日志事件

```php
use Larmias\Log\Events\LogWrite;

// 监听日志写入事件
$eventDispatcher->addListener(LogWrite::class, function (LogWrite $event) {
    echo "日志写入: {$event->channel}, 日志数量: " . count($event->logs);

    foreach ($event->logs as $level => $entries) {
        echo "级别: {$level}, 条数: " . count($entries);
    }
});
```
