# HTTP 客户端

`Larmias\Client\HttpClient` 基于原生 socket 实现 HTTP/HTTPS 请求，返回 PSR-7 响应对象，支持同步、协程、SSE 流式读取、重定向、文件上传下载与自定义协议。

## 主要特性

- `get` / `post` / `put` / `delete` / `patch` / `head` / `options` / `json` 等快捷方法
- `query`、`json`、表单、`multipart` 文件上传、Basic 认证
- 自动跟随重定向，可配置最大次数
- SSE（Server-Sent Events）与 chunked 流式响应回调
- HTTPS 默认校验证书，可自定义 SSL context
- 协程环境下请求可让出，超时依赖 Timer

## 基本使用

```php
use Larmias\Client\HttpClient;

$client = new HttpClient(['timeout' => 5]);

$response = $client->get('https://api.example.com/users', [
    'query' => ['page' => 1, 'limit' => 10],
]);

echo $response->getStatusCode();          // 200
echo $response->getHeaderLine('Content-Type');
echo (string)$response->getBody();        // 响应内容
```

响应类型为 `Psr\Http\Message\ResponseInterface`，具体是 `Larmias\Client\Http\Response`，可使用 `getStatusCode()`、`getHeaders()`、`getHeaderLine()`、`getBody()` 等方法。

### 发送 JSON

```php
$response = $client->json('https://api.example.com/users', [
    'name' => 'Larmias',
    'email' => 'hello@example.com',
]);
```

`json()` 等价于 `POST` + `json` 选项，会自动设置 `Content-Type: application/json`。

### 提交表单与 Basic 认证

```php
// 数组 body 会编码为 application/x-www-form-urlencoded
$client->post('https://api.example.com/login', [
    'body' => ['username' => 'admin', 'password' => '123456'],
]);

// Basic 认证
$client->get('https://api.example.com/profile', [
    'auth' => ['admin', 'secret'],
]);

// 自定义请求头
$client->get('https://api.example.com/profile', [
    'headers' => [
        'Authorization' => 'Bearer token',
        'Accept' => 'application/json',
    ],
]);
```

## 配置项

创建客户端时传入的选项会成为默认值，单次请求可再次覆盖。

| 选项 | 默认值 | 说明 |
| --- | --- | --- |
| `timeout` | `3` | 请求总超时（秒），同时用于收/发超时 |
| `connect_timeout` | 同 `timeout` | 连接超时（秒） |
| `method` | `GET` | 请求方法，快捷方法会自动覆盖 |
| `version` | `1.1` | HTTP 版本 |
| `headers` | `[]` | 请求头，键名大小写不敏感 |
| `body` | `''` | 请求体；数组会按表单编码 |
| `json` | `null` | JSON 请求体，传入后自动序列化并设置 Content-Type |
| `query` | `[]` | 追加到 URL 的查询参数，会与 URL 原有 query 合并 |
| `auth` | `null` | Basic 认证，格式为 `[用户名, 密码]` |
| `ssl` | `[]` | HTTPS 的 SSL context 选项 |
| `protocol` | `Larmias\Client\Http\Protocol::class` | 自定义响应解析协议类 |
| `allow_redirects` | `false` | 是否跟随 301/302/303/307/308 |
| `max_redirects` | `5` | 最大跟随次数 |
| `stream` | `false` | 流式回调（Closure） |
| `stream_callback` | `null` | 与 `stream` 等价，用于单独指定回调 |
| `async` | `false` | 协程环境下启用异步读取 |

也可以通过 `setOptions()` 修改默认值：

```php
$client->setOptions(['timeout' => 10, 'headers' => ['X-App' => 'larmias']]);
```

## 文件上传与下载

```php
$response = $client->upload('https://api.example.com/upload', [
    'attachment' => [
        'path' => '/path/to/file.txt',   // 也可用 tmp_name
        'name' => 'file.txt',            // 可选，默认取文件名
        'type' => 'text/plain',          // 可选，默认 application/octet-stream
    ],
], [
    'form_data' => ['note' => 'hello'],
]);

// 也可直接传内容，不读文件
$client->upload('https://api.example.com/upload', [
    'attachment' => [
        'name' => 'hello.txt',
        'content' => 'file content',
    ],
]);

// 下载到本地，自动创建目录
$client->download('https://example.com/file.bin', '/path/to/save/file.bin');
```

`upload()` 使用 `multipart/form-data`，自动生成 boundary；`download()` 返回原始响应对象，并把响应体写入指定路径。

## 重定向

默认不跟随重定向，会直接返回 3xx 响应：

```php
$response = $client->get('https://example.com/redirect');
echo $response->getStatusCode();                  // 302
echo $response->getHeaderLine('Location');
```

开启后自动跟随；301/302/303 会转为 GET 并清理请求体相关头，超过 `max_redirects` 抛出 `RuntimeException`：

```php
$response = $client->get('https://example.com/redirect', [
    'allow_redirects' => true,
    'max_redirects' => 5,
]);
```

## 流式响应（SSE / chunked）

流式请求必须在事件循环中运行（无事件循环会抛出 `RuntimeException`）。回调会收到三类值：

- `Larmias\Client\Http\Response`：响应头到达时
- `Larmias\Client\Http\SseEvent`：SSE 事件（`text/event-stream`）
- `string`：chunked 响应的数据块

```php
use Larmias\Client\Http\SseEvent;
use Larmias\Client\HttpClient;
use Larmias\Client\Http\Response as HttpResponse;

$client = new HttpClient();

$client->request('https://example.com/sse', [
    'stream' => function (mixed $event) use ($client): void {
        if ($event instanceof HttpResponse) {
            echo "status: {$event->getStatusCode()}\n";
        } elseif ($event instanceof SseEvent) {
            echo "[{$event->getEvent()}] {$event->getData()}\n";
        } elseif (is_string($event)) {
            echo $event;
        }
    },
]);

// 需要提前结束时调用
$client->close();
```

`SseEvent` 提供 `getId()`、`getEvent()`、`getData()`、`getRetry()` 与 `toArray()`。流式模式下客户端会保持连接并发送 `Connection: keep-alive`；关闭时调用 `close()` 即可。

## HTTPS / TLS

URL 为 `https` 时自动使用 SSL 连接，默认开启 `verify_peer` 与 `verify_peer_name`。自定义证书通过 `ssl` 选项传入，会与默认校验选项合并：

```php
$response = $client->get('https://example.com/api', [
    'ssl' => [
        'cafile' => '/path/to/ca.pem',
        'peer_name' => 'example.com',
    ],
]);
```

## 协程与自定义协议

在 Swoole / Workerman 等提供事件循环的引擎中，框架的 `ClientServiceProvider` 会把 Coroutine、EventLoop、Timer 注入 `Runtime`。协程环境下请求读取会挂起当前协程而不是阻塞进程，超时由 Timer 控制。

`async` 选项用于显式启用协程异步读取，要求已注册事件循环与协程运行时，且存在 Timer 或 `timeout <= 0`，否则会抛出 `InvalidArgumentException`。

如需自定义 HTTP 解析，可继承 `Larmias\Client\Http\Protocol` 并通过 `protocol` 选项传入类名：

```php
$client->get('https://example.com/raw', [
    'protocol' => MyHttpProtocol::class,
]);
```

## 错误处理

```php
use Larmias\Client\HttpClient;

try {
    $client = new HttpClient(['timeout' => 2]);
    $response = $client->get('https://example.com/slow');
} catch (\InvalidArgumentException $e) {
    // URL 或参数不合法
} catch (\RuntimeException $e) {
    // 超时、响应不完整、流式模式缺少事件循环等
}
```

## API 速查

| 方法 | 说明 |
| --- | --- |
| `request(string $url, array $options = [])` | 发起请求，返回 PSR-7 响应 |
| `get` / `post` / `put` / `delete` / `patch` / `head` / `options` | 对应 HTTP 方法 |
| `json(string $url, array $data, array $options = [])` | 发送 JSON POST |
| `upload(string $url, array $files, array $options = [])` | multipart 文件上传 |
| `download(string $url, string $savePath, array $options = [])` | 下载响应体到文件 |
| `getOptions()` / `setOptions(array $options)` | 读取/设置默认选项 |
| `getClient()` | 获取当前或最近使用的底层 TcpClient |
| `close()` | 关闭连接并停止流式读取 |
