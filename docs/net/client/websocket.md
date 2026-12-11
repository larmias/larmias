# WebSocket 客户端

`Larmias\Client\WebSocketClient` 提供 WebSocket 客户端能力，负责 TCP 连接、HTTP 升级握手、帧收发、控制帧处理、心跳与断线重连。

## 主要特性

- 支持 `ws://` 与 `wss://` URI，自动解析主机、端口、路径和查询参数
- 完整校验 101 握手响应，兼容握手响应与首个数据帧在同一个 TCP 包中返回
- 文本/二进制帧收发，自动重组分片消息，Ping/Pong 自动响应，Close 完成关闭握手
- 心跳检测 PONG 超时，断线后可按配置自动重连
- `connect` / `data` / `close` / `reconnect` / `error` 事件
- 同步拉取与事件循环下的异步回调
- wss 默认校验证书，可自定义 SSL 选项

## 基本使用

```php
use Larmias\Client\WebSocketClient;

$client = new WebSocketClient([
    'uri' => 'ws://127.0.0.1:9501/ws?token=abc',
    'timeout' => 3,
]);

$client->connect();
$client->sendText('hello');

$frame = $client->recv(['timeout' => 3]);
if ($frame !== null && $frame->isText()) {
    echo $frame->getPayload();
}

$client->close();
```

`connect()` 会完成 TCP 连接与 WebSocket 握手，成功后 `isConnected()` 与 `isHandshake()` 均为 `true`。`recv()` 返回 `Larmias\Client\WebSocket\Frame`，超时或连接关闭时返回 `null`。

## 配置项

| 选项 | 默认值 | 说明 |
| --- | --- | --- |
| `uri` | — | `ws://` 或 `wss://` 地址；同一次 `setOptions()` 中显式传入的 host/port/path/ssl 会覆盖解析结果 |
| `host` | `127.0.0.1` | 服务端地址 |
| `port` | `80` | 服务端端口，`wss` 默认 443 |
| `path` | `/` | 握手路径 |
| `query` | `''` | 握手查询字符串 |
| `headers` | `[]` | 附加握手请求头 |
| `timeout` | `3` | 连接、握手与接收超时（秒） |
| `ssl` | `false` | 是否使用 wss；由 `uri` 自动推导 |
| `ssl_options` | `[]` | SSL context 选项，默认开启证书校验 |
| `protocol` | `Larmias\Client\WebSocket\Protocol::class` | 帧解析协议 |
| `ping_interval` | `0` | 心跳间隔（毫秒），需要 Timer 且仅异步模式生效；为 0 时不发送心跳 |
| `ping_data` | `''` | 心跳内容 |
| `auto_connect` | `false` | 构造时自动连接 |
| `break_reconnect` | `false` | 被动断开后自动重连 |
| `async` | `null` | `null` 表示自动：存在事件循环且处于协程时启用异步；`true` 请求异步，仍需事件循环 |
| `event` | `[]` | 事件名到回调的映射 |
| `max_package_size` | `8388608` | 单帧最大字节数（8 MiB） |

`uri` 只接受 `ws` / `wss` 协议，其他协议会抛出 `RuntimeException`。

## 发送与接收

```php
use Larmias\Client\WebSocket\Frame;

// 发送文本 / 二进制
$client->sendText('hello');
$client->sendBinary("\x00\x01\x02binary");

// 直接发送帧
$client->send(Frame::text('hello'));
$client->send(Frame::binary($data));

// 接收一帧
$frame = $client->recv(['timeout' => 3]);
$payload = $frame?->getPayload();

// 接收一条完整消息，自动重组分片并跳过控制帧
$message = $client->recvMessage(['timeout' => 3]);
echo $message?->getPayload();
```

客户端发送的帧会自动设置掩码。`send()`、`sendText()`、`sendBinary()` 返回写入字节数，未连接返回 `false`。`recvMessage()` 遇到意外的 continuation 帧会触发 `error` 事件并返回 `null`。

帧常用方法：

| 方法 | 说明 |
| --- | --- |
| `getPayload()` / `setPayload()` | 读取/设置载荷 |
| `getOpcode()` / `isFin()` / `isControl()` | 读取操作码，判断是否结束帧、控制帧 |
| `isText()` / `isBinary()` | 判断文本/二进制帧 |
| `isPing()` / `isPong()` / `isClose()` | 判断控制帧类型 |
| `getCloseCode()` / `getCloseReason()` | 读取关闭码与原因 |
| `Frame::create()` / `Frame::text()` / `Frame::binary()` / `Frame::ping()` / `Frame::pong()` / `Frame::close()` | 快捷创建帧 |
| `encode()` / `Frame::decode()` | 帧编解码 |

## 事件

```php
use Larmias\Client\Constants;
use Larmias\Client\WebSocket\Frame;
use Larmias\Client\WebSocketClient;

$client = new WebSocketClient(['uri' => 'ws://127.0.0.1:9501/ws']);

$client->on(Constants::EVENT_CONNECT, function () {
    echo "handshake ok\n";
});

$client->on(Constants::EVENT_DATA, function (Frame $frame) {
    echo "frame: {$frame->getPayload()}\n";
});

$client->on(Constants::EVENT_CLOSE, function () {
    echo "closed\n";
});

$client->on(Constants::EVENT_ERROR, function (\Throwable $e) {
    echo "error: {$e->getMessage()}\n";
});

$client->on(Constants::EVENT_RECONNECT, function () {
    echo "reconnected\n";
});

$client->connect();
```

无论同步拉取还是异步回调，收到帧都会触发 `data` 事件；`recv()` 也会触发该事件。服务端 ping 会自动回 pong，收到 close 帧会自动完成关闭握手并触发 `close` 事件。帧解析失败时触发 `error` 事件。

## 控制帧与关闭

```php
$client->ping('heartbeat');
$client->pong('heartbeat');

// 主动发送关闭帧并断开，触发一次 close 事件，不自动重连
$client->close(1000, 'bye');

// 释放连接资源；已握手时同样触发一次 close 事件
$client->destroy(true, 1000, 'bye');

// 断开后重新握手，仅成功时触发 reconnect 事件
$client->reconnect();
```

`close()` 与 `destroy()` 都只触发一次 `close` 事件；`reconnect()` 不触发 `close` 事件。主动关闭不会触发自动重连。`reason` 超过控制帧容量（123 字节）时会按 UTF-8 边界截断，不会因为关闭原因过长而抛出异常。

## 心跳与自动重连

```php
$client = new WebSocketClient([
    'uri' => 'ws://127.0.0.1:9501/ws',
    'ping_interval' => 30000,
    'ping_data' => 'ping',
    'break_reconnect' => true,
]);
```

心跳间隔以毫秒为单位，需要 Timer，且只在异步（事件驱动）模式下启动。同步模式下帧只能靠主动 `recv()` 消费，心跳发出的 PING 读不到回包，会把健康连接误判为失联，因此同步模式不启动心跳定时器。

每个心跳发送 PING；上一次 PING 发出之后没有收到任何帧（数据帧、PONG、PING 都算）就判定对端失联，关闭连接并在开启 `break_reconnect` 时重连。对端主动断开或收到 close 帧时也会按该配置重连。协议解析失败属于致命错误，只触发 `error` 事件并关闭连接，不触发重连。

可在 `close` 回调中修改连接参数，重连会使用新配置：

```php
$client->on(Constants::EVENT_CLOSE, function () use ($client) {
    $client->setOptions(['uri' => 'ws://127.0.0.1:9502/ws']);
});
```

## TLS（wss）

```php
$client = new WebSocketClient([
    'uri' => 'wss://example.com/ws',
    'ssl_options' => [
        'cafile' => '/path/to/ca.pem',
        'peer_name' => 'example.com',
    ],
]);
```

默认开启 `verify_peer` 与 `verify_peer_name`，`ssl_options` 会覆盖同名默认项。

## 异步模式

异步模式需要事件循环（由 `ClientServiceProvider` 注入）。连接后通过 `data` 事件处理帧：

```php
use Larmias\Client\Constants;
use Larmias\Client\WebSocket\Frame;
use Larmias\Client\WebSocketClient;

$client = new WebSocketClient([
    'uri' => 'ws://127.0.0.1:9501/ws',
    'async' => true,
]);

$client->on(Constants::EVENT_DATA, function (Frame $frame) {
    echo $frame->getPayload();
});

$client->connect();
$client->sendText('hello');

// 在事件循环中按需结束
$client->close();
```

## API 速查

| 方法 | 说明 |
| --- | --- |
| `connect()` | 建立连接并完成握手 |
| `send()` / `sendText()` / `sendBinary()` | 发送帧 / 文本 / 二进制，返回字节数或 `false` |
| `recv(array $options = [])` | 接收一帧，返回 `?Frame` |
| `recvMessage(array $options = [])` | 接收并重组一条完整消息，返回 `?Frame` |
| `ping()` / `pong()` | 发送 Ping/Pong 控制帧，返回 `bool` |
| `close(int $code = 1000, string $reason = '')` | 发送关闭帧并断开 |
| `destroy(bool $destroy = true, int $code = 1000, string $reason = '')` | 释放连接资源 |
| `reconnect()` | 断开后重新连接并握手 |
| `isConnected()` / `isHandshake()` | 连接/握手状态 |
| `on()` / `setOptions()` / `getOptions()` | 事件与配置 |
| `getClient()` | 获取底层 `TcpClient` |
