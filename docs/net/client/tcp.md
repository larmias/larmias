# TCP 客户端

`Larmias\Client\TcpClient` 是通用 TCP 客户端，提供连接管理、收发数据、心跳保活、断线重连、自定义分包协议和协程异步支持。

## 主要特性

- 同步 `send()` / `recv()` / `sendAndRecv()`，超时可控制
- `connect` / `data` / `close` / `reconnect` / `error` 事件
- 心跳探测与自动重连
- 自定义协议处理粘包/拆包，可限制单包大小
- 事件循环下的异步收发与协程挂起
- SSL 连接与连接池代理

## 基本使用

```php
use Larmias\Client\TcpClient;

$client = new TcpClient([
    'host' => '127.0.0.1',
    'port' => 2000,
    'timeout' => 3,
]);

$client->connect();

$client->send('hello');
$response = $client->recv(['timeout' => 3]);
echo $response;

// 发送并等待响应
$response = $client->sendAndRecv('ping');

$client->close();
```

`connect()` 在已连接时不会重复建连；`send()` 返回写入字节数，`false` 表示发送失败；`recv()` 返回解包后的数据，超时或未连接返回 `false`。建连失败抛出 `ClientException`：连接被拒绝、目标不可达或域名解析失败会立即抛出，不再重试；其余错误（如连接超时）会在 `timeout` 预算内重试。

## 配置项

| 选项 | 默认值 | 说明 |
| --- | --- | --- |
| `host` | `127.0.0.1` | 服务端地址 |
| `port` | `2000` | 服务端端口 |
| `timeout` | `3` | 连接超时（秒），也是默认发送超时 |
| `send_timeout` | `0` | 发送超时（秒），0 表示使用 `timeout` |
| `recv_timeout` | `0` | 接收超时（秒），0 表示不超时 |
| `rw_timeout` | 由 Socket 决定 | 底层 socket 读写超时 |
| `auto_connect` | `false` | 构造时自动连接 |
| `protocol` | `null` | 协议类，用于打包/解包 |
| `max_package_size` | `0` | 单包最大字节数，0 表示不限制 |
| `ping_interval` | `0` | 心跳间隔（毫秒），0 表示关闭；需要 Timer |
| `ping_data` | `PING` | 心跳数据，可为闭包 |
| `pong_data` | `PONG` | 期望的响应数据，可为闭包 |
| `ping_handler` | `null` | 自定义心跳回调，设置后覆盖默认逻辑 |
| `ping_timeout` | `1.0` | 心跳等待超时（秒） |
| `break_reconnect` | `false` | 被动断开后是否自动重连 |
| `async` | `false` | `null` 表示自动：存在事件循环且处于协程时启用异步；`true` 请求异步，仍需事件循环 |
| `buffered_recv` | `false` | 异步模式下缓冲已到达的数据，等待协程注册接收 |
| `sync_notify` | `true` | 异步发送时等待写缓冲排空 |
| `event` | `[]` | 事件名到回调的映射 |
| `ssl` | `false` | 是否使用 SSL 连接 |
| `context` | `[]` | 创建 socket 时使用的 stream context |
| `wait_sleep` | `0.01` | 同步空读时的等待间隔（秒） |

`blocking`、`read_buffer_size`、`write_buffer_size` 等选项会透传给底层 socket。可通过 `setOptions()` / `getOptions()` 在运行时调整，`getSocket()` 可获取底层 socket。

## 自定义协议

设置 `protocol` 后，`send()` 会自动调用协议的 `pack()`，`recv()` 会按协议切分完整数据包：

```php
use Larmias\Client\TcpClient;
use Larmias\Codec\Protocol\FrameProtocol;

$client = new TcpClient([
    'host' => '127.0.0.1',
    'port' => 2000,
    'protocol' => FrameProtocol::class,
    'max_package_size' => 2 * 1024 * 1024,
]);
```

自定义文本协议只需指定结束符：

```php
use Larmias\Codec\Protocol\TextProtocol;

class PipeProtocol extends TextProtocol
{
    protected string $eof = '|';
}

$client = new TcpClient([
    'host' => '127.0.0.1',
    'port' => 2000,
    'protocol' => PipeProtocol::class,
]);
```

发送原始字节时传 `rawData` 选项，跳过协议打包：

```php
$client->send($binary, ['rawData' => true]);
```

## 事件

```php
use Larmias\Client\Constants;
use Larmias\Client\TcpClient;

$client = new TcpClient(['host' => '127.0.0.1', 'port' => 2000]);

$client->on(Constants::EVENT_CONNECT, function (TcpClient $client) {
    echo "connected\n";
});

$client->on(Constants::EVENT_DATA, function (mixed $data) {
    echo "received: {$data}\n";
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

也可以在构造时通过 `event` 传入：

```php
$client = new TcpClient([
    'host' => '127.0.0.1',
    'port' => 2000,
    'event' => [
        Constants::EVENT_DATA => fn(mixed $data) => print($data),
    ],
]);
```

`error` 事件在异步模式下协议解析失败时触发，回调参数为 `Throwable`，随后连接关闭。

## 心跳与重连

```php
$client = new TcpClient([
    'host' => '127.0.0.1',
    'port' => 2000,
    'ping_interval' => 30000,     // 每 30 秒发一次心跳（需 Timer）
    'ping_data' => 'PING',
    'pong_data' => 'PONG',
    'ping_timeout' => 1.0,
    'break_reconnect' => true,    // 被动断开后自动重连
]);

// 手动探测
if ($client->ping()) {
    echo "alive\n";
}
echo $client->isLastPongMatched() ? 'pong matched' : 'pong mismatched';

// 手动重连（仅成功时触发 reconnect 事件）
$client->reconnect();
```

`close()` 与 `destroy(true)` 只关闭连接，不触发重连；`destroy(false)` 在 `break_reconnect` 为 `true` 时重连。重连成功才触发 `reconnect` 事件。

## 异步与协程

异步模式需要事件循环（由 `ClientServiceProvider` 从容器注入）。回调风格示例：

```php
use Larmias\Client\Constants;
use Larmias\Client\TcpClient;

$client = new TcpClient([
    'host' => '127.0.0.1',
    'port' => 2000,
    'async' => true,
    'event' => [
        Constants::EVENT_DATA => function (mixed $data) {
            echo "push: {$data}\n";
        },
    ],
]);

$client->connect();
$client->send('hello');

// 单次读取走回调
$client->recv([
    'timeout' => 3,
    'success' => function (mixed $data) {
        echo "recv: {$data}\n";
    },
]);
```

`async` 为 `null` 时，存在事件循环且当前处于协程即启用异步；模式在连接建立时确定，之后可通过 `setOptions()` 切换。异步模式下 `send()` 的返回值表示已入队的字节数（含协议打包后的长度），打包失败或未连接返回 `false`；入队后不可恢复的写入错误会触发一次 `error` 事件并关闭连接、唤醒挂起的接收者。暂时不可写（EAGAIN）会保留在发送缓冲中等待重试。协程中直接 `recv()` 会挂起当前协程；启用 `buffered_recv` 可避免数据先于等待者到达时丢包，此时读取超时会抛出 `RuntimeException`。同步 `recv()` 超时仍返回 `false`。

从异步切回同步时，已解码但未取走的数据会转存到同步队列；如果异步协议缓冲区里还有没拼完的半个包，切换会抛出 `RuntimeException`（字节流会从帧中部开始而永久失步），需要在帧边界再切。

## SSL 连接

```php
$client = new TcpClient([
    'host' => 'example.com',
    'port' => 443,
    'ssl' => true,
    'context' => [
        'ssl' => [
            'cafile' => '/path/to/ca.pem',
            'peer_name' => 'example.com',
        ],
    ],
]);
```

`context` 会作为 stream context 创建 socket；`ssl`、`rw_timeout`、`blocking`、`read_buffer_size`、`write_buffer_size` 等选项由 `TcpClient` 透传给底层 socket。

## 连接池代理

`Larmias\Client\Proxy\TcpClient` 通过 `TcpClientPool` 复用连接，继承 `Larmias\Pool\Proxy` 的租约语义：

- 普通方法（如 `ping()`）每次调用取还连接；
- 每个代理实例使用独立上下文键，多个代理在同一协程中交叉调用不会串用连接；
- `send()` 成功后连接会保留在**当前协程上下文**，由后续 `recv()` 在同一条连接上取响应，`recv()` 结束即归还（自动租约）；
- `use()` 建立显式租约，回调内的 `send()` / `recv()` 不会提前归还连接，只在最外层 `use()` 正常或异常退出时归还一次；
- 协程结束时兜底归还，不会漏还或重复归还；非协程环境不保留连接（池本身也只有一条连接）。

```php
use Larmias\Client\Proxy\TcpClient as TcpClientProxy;

/** @var TcpClientProxy $client */
$client = app()->make(TcpClientProxy::class, [
    'config' => [
        'host' => '127.0.0.1',
        'port' => 2000,
        'timeout' => 3,
        'pool' => [
            'min_active' => 1,
            'max_active' => 10,
            'wait_timeout' => 3.0,
            'max_idle_time' => 60.0,
        ],
    ],
]);

// 推荐：一次调用完成请求-响应
$client->sendAndRecv('hello');

// 需要分步发送/接收时，用 use() 把整段逻辑绑定在同一条连接上
$client->use(function ($connection) use ($client) {
    $client->send('hello');
    return $client->recv(['timeout' => 3]);
});
```

连接池选项包括 `min_active`、`max_active`、`wait_timeout`、`max_idle_time`、`max_lifetime`、`heartbeat`、`close_on_destruct`。

池内连接的约定：

- 强制关闭自动连接与心跳（`auto_connect`、`ping_interval`），由池统一管理生命周期；
- `async` 默认在「协程 + 事件循环 + 定时器」三者都具备时开启（此时 `sendAndRecv()` 会挂起当前协程而不是阻塞 worker），任一条件缺失就退回同步；
- 池健康检查只判断连接是否存活，不再向业务协议流注入 `PING` 帧；
- 归还前会校验连接"干净"（无残留帧、无挂起读取、无待发送数据、无在途请求），不干净的直接销毁重建，避免下一个借用者读到上一个人的数据。

::: tip 不要跨调用手动配对
`$proxy->send()` / `$proxy->recv()` 的配对依赖协程上下文保留连接；在非协程或跨协程使用时请改用 `sendAndRecv()` 或 `use()`。只 `send()` 不 `recv()` 的连接会被判定为在途请求，归还时销毁而不是复用。
:::

## API 速查

| 方法 | 说明 |
| --- | --- |
| `connect()` | 建立连接并触发 `connect` 事件 |
| `send(string $data, array $options = [])` | 发送数据，返回字节数或 `false` |
| `recv(array $options = [])` | 接收一个完整数据包，可传 `timeout` / `length` / `success` |
| `sendAndRecv(string $data, array $options = [])` | 发送后等待响应 |
| `isConnected()` | 是否处于连接状态 |
| `ping()` / `isLastPongMatched()` | 心跳探测与结果检查 |
| `close()` / `destroy(bool $destroy = true)` | 关闭连接 / 释放资源 |
| `reconnect()` | 断开后重连 |
| `pushData(string $data)` | 把外部已读数据喂给协议处理器 |
| `getSocket()` | 获取底层 socket |
| `setOptions()` / `getOptions()` | 运行时调整选项 |
