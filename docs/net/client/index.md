# 客户端

`larmias/client` 是框架内置的客户端组件，基于 PHP 原生 socket 实现 TCP、HTTP、WebSocket 客户端能力，支持同步调用与协程/事件循环下的异步调用，不依赖 cURL 扩展。

## 主要特性

- TCP 客户端：连接管理、收发数据、心跳、断线重连、自定义协议
- HTTP 客户端：PSR-7 响应、JSON/表单、文件上传下载、重定向、Cookie、SSE 流式响应
- WebSocket 客户端：握手、帧编解码、分片重组、Ping/Pong、关闭握手、心跳与自动重连
- 同步/异步双模式：无事件循环时可同步使用，接入 Swoole / Workerman 事件循环后可异步使用
- 连接池代理：TCP 客户端支持通过连接池复用连接，并在协程上下文中保持连接

## 安装

```bash
composer require larmias/client
```

要求 PHP 8.1 及以上。组件通过 `composer.json` 的 `extra.larmias.providers` 自动注册 `ClientServiceProvider`，无需手动配置。

服务提供器会把容器中的 `TimerInterface`、`EventLoopInterface`、`CoroutineInterface` 注入到 `Larmias\Client\Runtime`。异步能力和流式请求依赖这些运行时组件；如果只做普通同步请求，不需要额外配置。

## 组件一览

| 客户端 | 主要类 | 说明 |
| --- | --- | --- |
| HTTP | `Larmias\Client\HttpClient` | 发送 HTTP/HTTPS 请求，支持 SSE / chunked 流式响应 |
| TCP | `Larmias\Client\TcpClient` | 通用 TCP 连接，支持自定义分包协议 |
| TCP 代理 | `Larmias\Client\Proxy\TcpClient` | 基于连接池的 TCP 客户端，协程内复用连接 |
| WebSocket | `Larmias\Client\WebSocketClient` | WebSocket 客户端，帧级别收发与事件回调 |

详细用法见：

- [HTTP 客户端](/net/client/http)
- [TCP 客户端](/net/client/tcp)
- [WebSocket 客户端](/net/client/websocket)

## 事件机制

TCP 与 WebSocket 客户端共用一组事件名，定义在 `Larmias\Client\Constants`：

| 常量 | 事件名 | 说明 |
| --- | --- | --- |
| `Constants::EVENT_CONNECT` | `connect` | 连接建立（WebSocket 为握手完成）时触发 |
| `Constants::EVENT_DATA` | `data` | 收到一包数据时触发 |
| `Constants::EVENT_RECONNECT` | `reconnect` | 重连成功后触发 |
| `Constants::EVENT_CLOSE` | `close` | 连接关闭时触发 |
| `Constants::EVENT_ERROR` | `error` | 连接或协议处理异常时触发，回调参数为 `Throwable` |

可以通过 `on()` 注册，也可以在构造参数里通过 `event` 一次传入：

```php
use Larmias\Client\Constants;
use Larmias\Client\TcpClient;

$client = new TcpClient([
    'host' => '127.0.0.1',
    'port' => 2000,
    'event' => [
        Constants::EVENT_CONNECT => function (TcpClient $client) {
            echo "connected\n";
        },
        Constants::EVENT_DATA => function (mixed $data) {
            echo "received: {$data}\n";
        },
    ],
]);

$client->on(Constants::EVENT_CLOSE, function () {
    echo "closed\n";
});
```

## 自定义协议

TCP 与 HTTP 客户端都支持通过 `protocol` 选项传入实现了 `Larmias\Contracts\ProtocolInterface` 的类名，用于处理粘包/拆包或自定义编解码。

```php
use Larmias\Codec\Protocol\FrameProtocol;
use Larmias\Client\TcpClient;

$client = new TcpClient([
    'host' => '127.0.0.1',
    'port' => 2000,
    'protocol' => FrameProtocol::class,
    'max_package_size' => 2 * 1024 * 1024,
]);
```

也可以继承框架自带的文本协议，只改分隔符：

```php
use Larmias\Codec\Protocol\TextProtocol;

class PipeProtocol extends TextProtocol
{
    protected string $eof = '|';
}
```

设置 `protocol` 后，`send()` 会自动调用协议的 `pack()`，`recv()` 返回解包后的完整数据包；如需发送原始字节，可传 `['rawData' => true]`。

## 错误处理

- 连接失败会抛出 `Larmias\Contracts\Client\ClientException`（底层 socket 创建失败）。
- URL / URI 非法、参数不合法会抛出 `InvalidArgumentException`。
- 请求超时、响应不完整、流式模式缺少事件循环等会抛出 `RuntimeException`。
- 协议解析失败会触发 `error` 事件并关闭连接（同步与异步模式一致）。

建议在使用完成后调用 `close()` 或 `destroy()` 主动释放连接；客户端析构时也会尝试关闭底层连接。
