# HTTP 客户端

`Larmias\Client\HttpClient` 基于原生 socket 发送 HTTP/HTTPS 请求，返回 PSR-7 响应对象；支持同步与协程请求、SSE / chunked 流式回调、重定向、Cookie、gzip/deflate 解压、文件上传下载和自定义协议。

## 主要特性

- `get` / `post` / `put` / `delete` / `patch` / `head` / `options` / `json` 快捷方法
- `query`、`json`、表单、`multipart` 文件上传、Basic 认证与实例级 Cookie
- 自动跟随重定向；跨源跳转会移除凭据
- 流式请求返回真实响应头，回调只接收 SSE 事件或数据块
- 自动解压 gzip / deflate 响应体；`download()` 直接写入文件
- HTTPS 默认校验证书，可自定义 SSL context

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

### Cookie

开启 `cookies` 后，响应中的 `Set-Cookie` 按域名、路径、`Secure` 和过期时间保存，后续请求自动携带匹配的 Cookie。未显式指定 `Domain` 的 Cookie 仅匹配当前主机，显式指定 `Domain` 时按域后缀匹配。Cookie 仅保存在当前实例内存中。

```php
$client = new HttpClient(['cookies' => true]);

$client->get('https://example.com/login');
$client->get('https://example.com/profile');

$client->getCookieJar()->clear();
```

关闭 `cookies` 后不发送也不保存 Cookie；显式传入的 `Cookie` 请求头始终有效。

## 配置项

创建客户端时传入的选项会成为默认值，单次请求可再次覆盖。

| 选项 | 默认值 | 说明 |
| --- | --- | --- |
| `timeout` | `3` | 请求总超时（秒），同时用于收/发超时 |
| `connect_timeout` | 同 `timeout` | 连接超时（秒），包含重试耗时 |
| `method` | `GET` | 请求方法，快捷方法会自动覆盖 |
| `version` | `1.1` | HTTP 版本，格式为 `数字.数字` |
| `headers` | `[]` | 请求头，键名大小写不敏感 |
| `body` | `''` | 请求体；数组会按表单编码 |
| `json` | `null` | JSON 请求体，传入后自动序列化并设置 Content-Type |
| `query` | `[]` | 追加到 URL 的查询参数，会与 URL 原有 query 合并 |
| `auth` | `null` | Basic 认证，格式为 `[用户名, 密码]` |
| `cookies` | `false` | 启用实例级 Cookie 存取 |
| `ssl` | `[]` | HTTPS 的 SSL context 选项 |
| `protocol` | `Larmias\Client\Http\Protocol::class` | 自定义响应解析协议类 |
| `allow_redirects` | `false` | 是否跟随 301/302/303/307/308 |
| `max_redirects` | `5` | 最大跟随次数 |
| `stream` | `false` | 流式回调 `Closure` |
| `stream_callback` | `null` | 与 `stream` 等价，用于单独指定回调 |
| `async` | `false` | 设为 `true` 时要求非流式请求运行在协程中；协程环境下自动使用协程读取；异步模式下 `send()` 返回值表示已入队字节数，实际写失败通过 `error` 事件通知 |
| `sink` | `null` | 可写资源，响应体连同 gzip/deflate 解压结果直接写入其中 |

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
$response = $client->download('https://example.com/file.bin', '/path/to/save/file.bin');
echo $response->getStatusCode();
```

`upload()` 使用 `multipart/form-data`，自动生成 boundary。`download()` 将响应体直接写入文件，不占内存，返回响应对象的 body 为空；每次下载使用独立临时文件，完整成功后替换目标路径，失败只清理本次临时文件。通过 `sink` 可写入任意可写流；写入前会按 `Content-Encoding` 边收边解压（支持 gzip / deflate，多层编码按逆序解码，gzip 支持多成员拼接），遇到不支持的编码会抛出 `RuntimeException`，不会把压缩数据写进文件；压缩流被截断或写入失败时会抛出异常。解压完成后响应对象的 `Content-Encoding`、`Transfer-Encoding`、`Content-Length` 会被移除。

## 重定向

默认不跟随重定向，会直接返回 3xx 响应：

```php
$response = $client->get('https://example.com/redirect');
echo $response->getStatusCode();                  // 302
echo $response->getHeaderLine('Location');
```

开启后自动跟随；301/302 仅将 POST 转为 GET 并清理请求体相关头，303 保留 HEAD、其余方法转为 GET，307/308 保留方法与请求体，超过 `max_redirects` 抛出 `RuntimeException`：

```php
$response = $client->get('https://example.com/redirect', [
    'allow_redirects' => true,
    'max_redirects' => 5,
]);
```

跳转地址按 RFC 3986 解析并消解路径中的 `.` 与 `..`。跨源跳转会移除 `Authorization`、`Proxy-Authorization`、`Cookie` 请求头及 `auth` 配置，启用 `cookies` 时下一跳会按 `CookieJar` 重新计算 `Cookie`。

## 流式响应（SSE / chunked）

流式请求要求事件循环与协程环境，否则抛出 `RuntimeException`。`request()` 在响应头到达时返回真实状态码与响应头，响应体不进入该响应对象；回调只接收两类值：

- `Larmias\Client\Http\SseEvent`：SSE 事件（`text/event-stream`）
- `string`：chunked 响应的数据块

回调第二个参数为当前 `TcpClient`。流式请求同样在响应头阶段保存 Cookie 并按 `allow_redirects` 跟随重定向，重定向响应体会被丢弃，回调只接收最终响应的响应体数据。解析完成后连接自动关闭，也可提前调用 `close()`。连接关闭时若响应解析未完成，会触发 `Constants::EVENT_ERROR`，回调参数为 `Throwable`。

```php
use Larmias\Client\Http\SseEvent;
use Larmias\Client\HttpClient;

$client = new HttpClient();

$response = $client->request('https://example.com/sse', [
    'stream' => function (mixed $event): void {
        if ($event instanceof SseEvent) {
            echo "[{$event->getEvent()}] {$event->getData()}\n";
        } elseif (is_string($event)) {
            echo $event;
        }
    },
]);

echo $response->getStatusCode();
$client->close();
```

`SseEvent` 提供 `getId()`、`getEvent()`、`getData()`、`getRetry()` 与 `toArray()`。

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

协程环境下普通请求的读取会让出当前协程，超时由 Timer 控制。将 `async` 设为 `true` 可显式要求协程环境；非流式请求缺少事件循环或协程时会抛出 `InvalidArgumentException`。

自定义解析需实现 `Larmias\Contracts\ProtocolInterface`，通过 `protocol` 选项传入类名。使用自定义协议时，内建 gzip/deflate 解压与 `sink` 写入不生效。

```php
$client->get('https://example.com/raw', [
    'protocol' => MyHttpProtocol::class,
]);
```

## 错误处理

```php
use InvalidArgumentException;
use Larmias\Client\HttpClient;
use RuntimeException;

try {
    $client = new HttpClient(['timeout' => 2]);
    $response = $client->get('https://example.com/slow');
} catch (InvalidArgumentException $e) {
    // URL、协议、方法、路径或请求头不合法
} catch (RuntimeException $e) {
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
| `getCookieJar()` | 获取实例级 `CookieJar` |
| `getOptions()` / `setOptions(array $options)` | 读取/设置默认选项 |
| `getClient()` | 获取流式请求当前使用的 `TcpClient`；普通请求结束后为空 |
| `close()` | 关闭连接并停止流式读取 |
