# 调试组件

调试组件（`larmias/trace`）按批次收集一次请求内的 HTTP 请求、SQL、日志、缓存、Redis、异常与手动调试数据，并输出到 SocketLog 或 WebSocket 服务。

## 安装与配置

```bash
composer require larmias/trace
```

服务提供者由 `extra.larmias.providers` 自动注册。发布配置：

```bash
php bin/larmias vendor:publish -p Larmias\Trace\Providers\TraceServiceProvider
```

默认配置 `config/trace.php`：

```php
return [
    'enabled' => env('APP_DEBUG', false),
    'output_default' => env('TRACE_OUTPUT', 'socketLog'),
    'collectors' => [
        \Larmias\Trace\Contracts\TraceInterface::HTTP => \Larmias\Trace\Collectors\HttpCollector::class,
        \Larmias\Trace\Contracts\TraceInterface::SQL => \Larmias\Trace\Collectors\SqlExecutedCollector::class,
        \Larmias\Trace\Contracts\TraceInterface::LOG => \Larmias\Trace\Collectors\LogCollector::class,
        \Larmias\Trace\Contracts\TraceInterface::CACHE => \Larmias\Trace\Collectors\CacheCollector::class,
        \Larmias\Trace\Contracts\TraceInterface::REDIS => \Larmias\Trace\Collectors\RedisCollector::class,
        \Larmias\Trace\Contracts\TraceInterface::EXCEPT => \Larmias\Trace\Collectors\ExceptCollector::class,
        \Larmias\Trace\Contracts\TraceInterface::DEBUG => \Larmias\Trace\Collectors\DebugCollector::class,
    ],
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
    'listener' => [
        \Larmias\Trace\Listeners\HttpRequestListener::class,
        \Larmias\Trace\Listeners\DatabaseQueryExecutedListener::class,
        \Larmias\Trace\Listeners\LogWriteListener::class,
        \Larmias\Trace\Listeners\CacheOperatorListener::class,
        \Larmias\Trace\Listeners\RedisCommandListener::class,
    ],
];
```

| 配置 | 说明 |
| --- | --- |
| `enabled` | 是否注册 `listener` 中的监听器，默认取 `APP_DEBUG` |
| `output_default` | `output()` 未指定输出名时使用的配置键，默认 `socketLog` |
| `collectors` | 收集器名到类的映射，键可用 `TraceInterface` 常量或自定义字符串 |
| `output` | 输出名到 `handler` 及其参数的映射 |
| `listener` | 监听器类列表，仅在 `enabled` 为 `true` 时注册 |

::: warning
`enabled` 只控制监听器注册，`Trace` 实例自身默认处于启用状态。关闭时不会自动收集和输出，但 `trace()` 仍可写入调试数据，此时需手动调用 `output()`。
:::

## 收集项

| 收集器 | 常量 / 键 | 输出标题 | 数据来源 |
| --- | --- | --- | --- |
| HTTP 请求 | `TraceInterface::HTTP`（`http`） | `HTTP` | `HttpRequestStart`、`HttpRequestEnd`，记录请求信息与运行时间 |
| SQL | `TraceInterface::SQL`（`sql`） | `SQL` | `QueryExecuted`，记录 SQL 与耗时 |
| 日志 | `TraceInterface::LOG`（`log`） | `日志` | `LogWrite` |
| 缓存 | `TraceInterface::CACHE`（`cache`） | `缓存` | `CacheRead`、`CacheWrite`、`CacheHas`、`CacheDelete`、`CacheClear` 及批量事件 |
| Redis | `TraceInterface::REDIS`（`redis`） | `Redis` | `CommandExecuted` |
| 异常 | `TraceInterface::EXCEPT`（`except`） | `异常` | `HttpRequestEnd` 携带的 `throwable` |
| 调试 | `TraceInterface::DEBUG`（`debug`） | `调试` | `trace()` 函数手动写入 |

只有 `HttpRequestListener` 会在 `HttpRequestEnd` 时自动调用 `output()`；`OPTIONS` 请求不输出。输出失败会被捕获并打印，不影响请求本身。

::: tip
缓存写入事件在当前版本中显示为 `get`，与读取事件使用相同的输出文本。
:::

## 记录与读取

`trace()` 只写入调试收集器，不触发输出：

```php
use function Larmias\Trace\trace;

trace('字符串信息');
trace(['key' => 'value']);
trace(new \RuntimeException('error'));
```

HTTP 请求结束时由监听器统一输出。CLI、命令或自定义场景中需显式调用 `output()`。

通过 Facade 使用：

```php
use Larmias\Trace\Contracts\TraceInterface;
use Larmias\Trace\Facade\TraceContext;

TraceContext::getCollector(TraceInterface::DEBUG)->afterHandle(['message' => 'hello']);
TraceContext::setTitle('订单调试');
TraceContext::output();
```

也可从容器获取 `Larmias\Trace\Contracts\TraceContextInterface` 并注入使用。常用方法：

| 方法 | 说明 |
| --- | --- |
| `enabled(bool $enabled)` | 启停当前 Trace；关闭后 `output()` 不发送 |
| `output(?string $name = null)` | 按输出名输出已实例化的收集器数据 |
| `getTrace(?int $cid = null)` | 获取当前（或指定协程 ID）的 Trace，首次调用时创建并生成批次 ID |
| `getBatchId()` / `setBatchId(?string $id = null)` | 读取 / 设置批次 ID，传 `null` 生成 `uniqid()` |
| `getTitle()` / `setTitle(?string $title = null)` | 读取 / 设置输出标题 |
| `getCollector(string $name)` | 获取收集器；配置中不存在时抛 `RuntimeException('collectors not exists:{name}')` |
| `getAllCollector()` | 返回**已实例化**的收集器，并非全部已配置收集器 |
| `hasCollector(string $name)` | 判断配置中是否存在该收集器 |
| `resetCollector(string $name)` / `resetAllCollector()` | 丢弃已实例化的收集器，下次获取时重新创建 |

::: warning 直接构造 Trace
`new Trace($container, $config)` 时配置必须包含 `batch_id`，否则首次 `getCollector()` 会因缺少该键产生警告。常规用法请通过 `TraceContext`、Facade 或 `trace()` 获取，它们会自动写入批次 ID。
:::

## 上下文、批次与标题

- 批次 ID 保存在上下文键 `trace.batch_id`，Trace 实例保存在上下文键 `TraceInterface::class`，因此每个协程拥有独立实例。`getTrace(?int $cid)` 可访问指定协程 ID 的实例。
- 默认输出标题为 `[日期时间]{批次ID}`。HTTP 请求结束时，`HttpCollector` 会覆盖为包含请求 URI、运行时间、吞吐率、内存消耗与文件加载数的标题。
- 先设置批次 ID 再首次调用 `getTrace()` / `getCollector()` / `trace()`；已创建的 Trace 不会因后续 `setBatchId()` 改变自身批次 ID。

```php
use Larmias\Trace\Facade\TraceContext;
use function Larmias\Trace\trace;

TraceContext::setBatchId('order-1001');
TraceContext::setTitle('订单调试');

go(function () {
    trace('协程内的调试信息');
    TraceContext::output();
});
```

## 输出方式

`output(?string $name = null)` 使用传入名称或 `output_default`，按 `output.{名称}.handler` 指定的类实例化输出器；名称不存在时抛 `RuntimeException('output not exists:{name}')`。

传给输出器的数据为 `['title' => string, 'tabs' => [收集器标题 => 已格式化消息数组]]`，没有数据的收集器不会出现在 `tabs` 中。

### SocketLog

默认输出，向 SocketLog 服务端（默认 `http://localhost:1116`）推送分组日志。浏览器标签页由请求头 `SocketLog(tabid=...&client_id=...)` 决定；未安装扩展时，也可以在 `User-Agent` 中携带相同内容。

| 配置 | 默认值 | 说明 |
| --- | --- | --- |
| `url` | `http://localhost:1116` | 服务地址 |
| `force_client_ids` | `[]` | 强制推送到的客户端 ID 列表 |
| `allow_client_ids` | `[]` | 允许的客户端 ID 白名单，为空不限制 |
| `connect_timeout` | `1` | 连接超时（秒） |
| `timeout` | `3` | 请求超时（秒） |
| `verify` | `false` | TLS 证书校验 |

没有 `tabid` 且 `force_client_ids` 为空时不发送；配置白名单后，`client_id` 必须在白名单内（或使用允许的强制 ID）。推送异常会被忽略。

### WebSocketLog

向 WebSocket 服务（默认 `http://localhost:8080`）的 `/logs` 推送消息。调试 ID 取自请求头 `x-debug-id`，缺省时使用配置 `debug_id`。

| 配置 | 默认值 | 说明 |
| --- | --- | --- |
| `url` | `http://localhost:8080` | 服务地址 |
| `debug_id` | `''` | 无请求头时使用的调试 ID |
| `ignore_error` | `false` | 为 `true` 时忽略推送异常，否则抛出异常 |
| `connect_timeout` | `1` | 连接超时（秒） |
| `timeout` | `3` | 请求超时（秒） |
| `ssl_verify` | `false` | TLS 证书校验 |

使用 `output('webSocketLog')`，或把 `output_default` 设为 `webSocketLog`。

### 自定义输出

实现 `OutputInterface`，构造参数 `config` 会收到该输出名的完整配置：

```php
use Larmias\Trace\Contracts\OutputInterface;

class FileOutput implements OutputInterface
{
    public function __construct(protected array $config = [])
    {
    }

    public function output(array $data): void
    {
        file_put_contents(
            $this->config['path'],
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        );
    }
}
```

```php
'output' => [
    'file' => [
        'handler' => FileOutput::class,
        'path' => runtime_path('trace.log'),
    ],
],
```

通过 `output('file')` 使用。

## 自定义收集器

继承 `BaseCollector`（或实现 `CollectorInterface`），并在 `collectors` 中注册：

```php
use Larmias\Trace\Collectors\BaseCollector;

class CustomCollector extends BaseCollector
{
    public function beforeHandle(array $args): void
    {
    }

    public function afterHandle(array $args): void
    {
        $this->collect($args, true);
    }

    public function format(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE);
    }

    public function getText(): string
    {
        return '自定义';
    }
}
```

```php
'collectors' => [
    // ... 其他收集器
    'custom' => CustomCollector::class,
],
```

```php
use Larmias\Trace\Facade\TraceContext;

TraceContext::getCollector('custom')->afterHandle(['message' => 'hello']);
TraceContext::output();
```

`BaseCollector::collect($data, true)` 追加一条记录；`messages()` 对每条记录调用 `format()`，`all()` 返回原始数据。
