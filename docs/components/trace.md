# 调试组件

调试组件是一个强大的调试和追踪工具，可以收集 HTTP 请求、SQL 查询、日志、缓存操作、Redis 命令、异常等信息，并通过 SocketLog 输出到浏览器控制台。

## 主要特性

- HTTP 请求追踪
- SQL 查询记录
- 日志收集
- 缓存操作追踪
- Redis 命令记录
- 异常捕获
- 调试信息输出
- 支持多种输出方式
- 批次管理
- 协程支持

## 安装与配置

### 安装

```bash
composer require larmias/trace
```

### 配置

```php
// config/trace.php
return [
    // 是否启用调试
    'enabled' => env('APP_DEBUG', false),

    // 默认输出方式
    'output_default' => env('TRACE_OUTPUT', 'socketLog'),

    // 收集器配置
    'collectors' => [
        \Larmias\Trace\Contracts\TraceInterface::HTTP => \Larmias\Trace\Collectors\HttpCollector::class,
        \Larmias\Trace\Contracts\TraceInterface::SQL => \Larmias\Trace\Collectors\SqlExecutedCollector::class,
        \Larmias\Trace\Contracts\TraceInterface::LOG => \Larmias\Trace\Collectors\LogCollector::class,
        \Larmias\Trace\Contracts\TraceInterface::CACHE => \Larmias\Trace\Collectors\CacheCollector::class,
        \Larmias\Trace\Contracts\TraceInterface::REDIS => \Larmias\Trace\Collectors\RedisCollector::class,
        \Larmias\Trace\Contracts\TraceInterface::EXCEPT => \Larmias\Trace\Collectors\ExceptCollector::class,
        \Larmias\Trace\Contracts\TraceInterface::DEBUG => \Larmias\Trace\Collectors\DebugCollector::class,
    ],

    // 输出配置
    'output' => [
        'socketLog' => [
            'handler' => \Larmias\Trace\Output\SocketLog::class,
            'url' => 'http://localhost:1116',
            'force_client_ids' => [],
            'allow_client_ids' => [],
        ],
        'webSocketLog' => [
            'handler' => \Larmias\Trace\Output\WebSocketLog::class,
            'url' => env('TRACE_WEBSOCKET_URL', 'http://localhost:8080'),
        ],
    ],

    // 事件监听器
    'listener' => [
        \Larmias\Trace\Listeners\HttpRequestListener::class,
        \Larmias\Trace\Listeners\DatabaseQueryExecutedListener::class,
        \Larmias\Trace\Listeners\LogWriteListener::class,
        \Larmias\Trace\Listeners\CacheOperatorListener::class,
        \Larmias\Trace\Listeners\RedisCommandListener::class,
    ],
];
```

## 基本概念

### 调试组件架构

调试组件由以下核心组件组成：

1. **Trace**：追踪器主类，管理收集器和输出
2. **TraceContext**：追踪上下文，管理批次和协程隔离
3. **Collector**：收集器，收集特定类型的数据
4. **Output**：输出器，将收集的数据输出到指定目标
5. **Listener**：监听器，监听事件并收集数据

### 收集器类型

- **HTTP**：HTTP 请求信息
- **SQL**：SQL 查询记录
- **LOG**：日志信息
- **CACHE**：缓存操作
- **REDIS**：Redis 命令
- **EXCEPT**：异常信息
- **DEBUG**：调试信息

## 基本使用

### 使用 TraceContext

```php
use Larmias\Trace\TraceContext;

$traceContext = $container->get(TraceContext::class);

// 启用或禁用追踪
$traceContext->enabled(true);

// 输出追踪信息
$traceContext->output();

// 获取批次ID
$batchId = $traceContext->getBatchId();

// 设置标题
$traceContext->setTitle('自定义标题');
```

### 使用 Trace

```php
use Larmias\Trace\Trace;

$trace = new Trace($container, $config);

// 启用或禁用追踪
$trace->enabled(true);

// 输出追踪信息
$trace->output();

// 设置标题
$trace->setTitle('自定义标题');

// 获取指定收集器
$httpCollector = $trace->getCollector(TraceInterface::HTTP);

// 获取所有收集器
$collectors = $trace->getAllCollector();

// 重置收集器
$trace->resetCollector(TraceInterface::HTTP);
$trace->resetAllCollector();
```

### 使用 trace 函数

```php
use function Larmias\Trace\trace;

// 输出调试信息
trace('这是一条调试信息');
trace(['key' => 'value']);
trace(new \Exception('测试异常'));
```

## 收集器

### HTTP 收集器

HTTP 收集器自动收集请求和响应信息：

```php
use Larmias\Trace\TraceContext;

$traceContext = $container->get(TraceContext::class);

// 获取 HTTP 收集器
$httpCollector = $traceContext->getCollector(TraceInterface::HTTP);

// 获取收集的消息
$messages = $httpCollector->messages();

// 获取所有数据
$data = $httpCollector->all();
```

HTTP 收集器会自动收集：
- 请求 URI
- 请求方法
- 请求 IP
- 请求时间
- 响应状态码
- 运行时间
- 吞吐率
- 内存消耗
- 文件加载数量

### SQL 收集器

SQL 收集器记录所有数据库查询：

```php
use Larmias\Trace\TraceContext;

$traceContext = $container->get(TraceContext::class);

// 获取 SQL 收集器
$sqlCollector = $traceContext->getCollector(TraceInterface::SQL);

// 获取查询记录
$queries = $sqlCollector->all();
```

### 日志收集器

日志收集器记录所有日志信息：

```php
use Larmias\Trace\TraceContext;

$traceContext = $container->get(TraceContext::class);

// 获取日志收集器
$logCollector = $traceContext->getCollector(TraceInterface::LOG);

// 获取日志记录
$logs = $logCollector->all();
```

### 缓存收集器

缓存收集器记录所有缓存操作：

```php
use Larmias\Trace\TraceContext;

$traceContext = $container->get(TraceContext::class);

// 获取缓存收集器
$cacheCollector = $traceContext->getCollector(TraceInterface::CACHE);

// 获取缓存操作记录
$operations = $cacheCollector->all();
```

### Redis 收集器

Redis 收集器记录所有 Redis 命令：

```php
use Larmias\Trace\TraceContext;

$traceContext = $container->get(TraceContext::class);

// 获取 Redis 收集器
$redisCollector = $traceContext->getCollector(TraceInterface::REDIS);

// 获取 Redis 命令记录
$commands = $redisCollector->all();
```

### 异常收集器

异常收集器记录所有异常信息：

```php
use Larmias\Trace\TraceContext;

$traceContext = $container->get(TraceContext::class);

// 获取异常收集器
$exceptCollector = $traceContext->getCollector(TraceInterface::EXCEPT);

// 获取异常记录
$exceptions = $exceptCollector->all();
```

### 调试收集器

调试收集器记录手动输出的调试信息：

```php
use Larmias\Trace\TraceContext;

$traceContext = $container->get(TraceContext::class);

// 获取调试收集器
$debugCollector = $traceContext->getCollector(TraceInterface::DEBUG);

// 手动收集调试信息
$debugCollector->afterHandle(['message' => '调试信息']);
```

## 输出方式

### SocketLog 输出

SocketLog 输出将追踪信息发送到浏览器控制台：

```php
use Larmias\Trace\Trace;

$trace = new Trace($container, $config);

// 使用 SocketLog 输出
$trace->output('socketLog');
```

SocketLog 配置：

```php
'socketLog' => [
    'handler' => \Larmias\Trace\Output\SocketLog::class,
    'url' => 'http://localhost:1116',
    'force_client_ids' => [],
    'allow_client_ids' => [],
],
```

### WebSocketLog 输出

第二个内置输出 `WebSocketLog` 把数据推送到 WebSocket 服务，配置更简单：

```php
'webSocketLog' => [
    'handler' => \Larmias\Trace\Output\WebSocketLog::class,
    'url' => env('TRACE_WEBSOCKET_URL', 'http://localhost:8080'),
],
```

通过 `output('webSocketLog')` 或把 `output_default` 设为 `webSocketLog` 使用。配置键名即输出名，`Trace::getOutput(?string $name)` 按名解析 `output.{name}.handler` 并由容器创建实例。

### 自定义输出

可以通过实现 `OutputInterface` 接口创建自定义输出方式：

```php
use Larmias\Trace\Contracts\OutputInterface;

class CustomOutput implements OutputInterface
{
    public function output(array $data): void
    {
        // 自定义输出逻辑
        file_put_contents('trace.log', json_encode($data, JSON_PRETTY_PRINT));
    }
}
```

## 批次管理

### 批次 ID

每次请求会自动生成一个批次 ID：

```php
use Larmias\Trace\TraceContext;

$traceContext = $container->get(TraceContext::class);

// 获取当前批次 ID
$batchId = $traceContext->getBatchId();
echo "批次 ID: " . $batchId . PHP_EOL;

// 设置自定义批次 ID
$traceContext->setBatchId('custom-batch-id');
```

### 标题管理

```php
use Larmias\Trace\TraceContext;

$traceContext = $container->get(TraceContext::class);

// 获取标题
$title = $traceContext->getTitle();

// 设置标题
$traceContext->setTitle('自定义标题');
```

## 协程支持

调试组件支持协程环境，每个协程有独立的追踪上下文：

```php
use Larmias\Trace\TraceContext;

$traceContext = $container->get(TraceContext::class);

// 在协程中使用
go(function () use ($traceContext) {
    // 每个协程有独立的批次 ID
    $batchId = $traceContext->getBatchId();
    echo "协程批次 ID: " . $batchId . PHP_EOL;

    // 输出追踪信息
    $traceContext->output();
});
```

## 事件监听

调试组件通过事件监听器自动收集数据。`TraceServiceProvider` 在 `boot()` 中读取 `config('trace.enabled')`：启用时，把 `config('trace.listener')` 中列出的监听器全部注册到事件系统；未启用则不注册。因此**通常无需手动实例化监听器**，按配置声明即可。

服务提供者在 `register()` 中绑定：

| 接口 | 默认实现 |
| --- | --- |
| `TraceInterface` | `Trace` |
| `TraceContextInterface` | `TraceContext` |

`TraceContext` 通过 `ContextInterface` 按协程隔离 Trace 实例，用 `BATCH_ID = 'trace.batch_id'` 键在上下文中保存批次 ID。

各监听器均实现 `ListenerInterface`，由 `listen()` 声明要监听的事件、`process()` 收集数据。它们的构造依赖（由容器注入）：

| 监听器 | 构造参数 |
| --- | --- |
| `HttpRequestListener` | `TraceContextInterface`、`ContextInterface`、可选 `CoroutineInterface` |
| `DatabaseQueryExecutedListener` | `TraceContextInterface` |
| `LogWriteListener` | `TraceContextInterface` |
| `CacheOperatorListener` | `TraceContextInterface` |
| `RedisCommandListener` | `TraceContextInterface` |

需要手动注册时，通过容器创建以自动注入依赖：

```php
use Larmias\Trace\Listeners\HttpRequestListener;

$listener = $container->get(HttpRequestListener::class);
```

但常规用法只需在 `trace.listener` 配置中列出类名，由 `TraceServiceProvider` 统一注册。

## 实际应用

### 请求调试

```php
use Larmias\Trace\TraceContext;

class DebugMiddleware
{
    public function __construct(
        protected TraceContext $traceContext,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // 启用追踪
        $this->traceContext->enabled(true);

        // 处理请求
        $response = $handler->handle($request);

        // 输出追踪信息
        $this->traceContext->output();

        return $response;
    }
}
```

### 性能分析

```php
use Larmias\Trace\TraceContext;

class PerformanceAnalyzer
{
    public function __construct(
        protected TraceContext $traceContext,
    ) {
    }

    public function analyze(): array
    {
        $httpCollector = $this->traceContext->getCollector(TraceInterface::HTTP);
        $sqlCollector = $this->traceContext->getCollector(TraceInterface::SQL);

        $httpData = $httpCollector->all();
        $sqlQueries = $sqlCollector->all();

        return [
            'request_time' => $httpData['run_time'] ?? 0,
            'memory_usage' => $httpData['memory'] ?? 0,
            'sql_count' => count($sqlQueries),
            'sql_queries' => $sqlQueries,
        ];
    }
}
```

### 错误追踪

```php
use Larmias\Trace\TraceContext;

class ErrorTracker
{
    public function __construct(
        protected TraceContext $traceContext,
    ) {
    }

    public function trackException(\Throwable $exception): void
    {
        $exceptCollector = $this->traceContext->getCollector(TraceInterface::EXCEPT);
        $exceptCollector->afterHandle(['exception' => $exception]);

        // 输出追踪信息
        $this->traceContext->output();
    }
}
```

### 自定义收集器

```php
use Larmias\Trace\Collectors\BaseCollector;

class CustomCollector extends BaseCollector
{
    public function beforeHandle(array $args): void
    {
        // 前置处理
    }

    public function afterHandle(array $args): void
    {
        // 后置处理
        $this->collect($args, true);
    }

    public function format(array $data): string
    {
        // 格式化数据
        return json_encode($data);
    }

    public function getText(): string
    {
        return '自定义';
    }
}
```

## 总结

调试组件提供了一个强大的调试和追踪工具，可以收集各种类型的信息并通过多种方式输出。通过合理使用这些功能，可以快速定位和解决问题。