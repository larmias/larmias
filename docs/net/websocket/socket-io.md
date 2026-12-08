# Socket.IO

`larmias/websocket-server` 提供 WebSocket 服务与 Socket.IO 协议支持：命名空间、房间、事件系统与消息推送。它依赖[运行容器](/core/engine)提供底层 Worker。

## 安装

```bash
composer require larmias/websocket-server
```

服务提供者 `WebSocketServerServiceProvider` 会注册这些默认绑定（均用 `bindIf`，可覆盖）：

| 契约 | 默认实现 |
|---|---|
| `ConnectionManagerInterface` | `ConnectionManager` |
| `RoomInterface` | `Room\Memory`（内存房间） |
| `PusherInterface` | `Emitter\Pusher` |
| `HandlerInterface` | `SocketIO\SocketIOHandler` |
| `EventInterface` | `Event` |
| `SidProviderInterface` | `SidProvider\LocalSidProvider` |
| `EncoderInterface` | `SocketIO\Parser\Encoder` |

若容器中有注解组件，还会注册 `#[IONamespace]`、`#[Event]` 两个注解到 `EventHandler`。

## 启动服务器

把 WebSocket Worker 加入运行容器（`tests/WebSocketServer/server.php` 的权威写法）：

```php
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\Kernel;
use Larmias\Engine\Support\EventBuilder;
use Larmias\Engine\WorkerConfig;
use Larmias\WebSocketServer\Contracts\EventInterface;
use Larmias\WebSocketServer\Server as WebSocketServer;
use Larmias\WebSocketServer\SocketIO\IO;
use Larmias\WebSocketServer\SocketIO\Socket;

Kernel::make($app->getContainer())
    ->addWorker(WorkerConfig::build()
        ->setType(WorkerType::WEBSOCKET_SERVER)
        ->setHost('0.0.0.0')
        ->setPort(9602)
        ->setCallbacks(
            EventBuilder::fromClass(WebSocketServer::class)
                ->on(Event::ON_WORKER_START, function () {
                    $io = IO::of();
                    $io->on(EventInterface::ON_CONNECT, function (Socket $socket) {
                        // 新连接
                    });
                    $io->on('joinRoom', function (Socket $socket, mixed $data) {
                        $socket->join($data);
                    });
                    $io->on(EventInterface::ON_DISCONNECT, function (Socket $socket) {
                        // 断开连接
                    });
                })
                ->build()
        )
    )
    ->run();
```

要点：

- Worker 类型是 `WorkerType::WEBSOCKET_SERVER`；
- 回调由 `EventBuilder::fromClass(WebSocketServer::class)` 生成，事件路由在 `ON_WORKER_START` 中注册；
- `EventInterface::ON_CONNECT` = `'connect'`、`ON_DISCONNECT` = `'disconnect'`，是框架内置事件。**没有 `connection` 事件**，别照搬其它 Socket.IO 实现的写法。

心跳配置读取 `config('websocket.ping_interval')` / `config('websocket.ping_timeout')`（毫秒），源码默认 `2500` / `6000`。

## IO 与命名空间

`IO::of(string $nsp = '/')` 返回一个 `IO` 实例（每次都是新实例，共享底层的房间与事件注册表）：

```php
use Larmias\WebSocketServer\SocketIO\IO;
use Larmias\WebSocketServer\Contracts\EventInterface;

$io = IO::of();          // 默认命名空间 /
$chat = IO::of('/chat'); // 指定命名空间

$io->on(EventInterface::ON_CONNECT, function (Socket $socket) {
    // 连接建立
});
$io->on('message', function (Socket $socket, mixed $data) {
    // 自定义事件
});
```

`IO` 提供 `on(name, handler)`、`getNamespace()`，并通过 `Emitter` trait 提供 `to()` / `in()` / `emit()` / `getSid()`。

### 注解方式

```php
use Larmias\WebSocketServer\Annotation\IONamespace;
use Larmias\WebSocketServer\Annotation\Event;

#[IONamespace('/chat')]          // 构造参数是 nsp
class ChatHandler
{
    #[Event]                     // 不传参时事件名取方法名
    public function onConnect(Socket $socket) { /* ... */ }

    #[Event('message')]          // 显式指定事件名
    public function handleMessage(Socket $socket, mixed $data) { /* ... */ }
}
```

`EventHandler` 会把注解方法注册为对应命名空间的事件处理器；方法名作为默认事件名。

## Socket 连接

事件回调第一个参数是 `Socket` 实例（由 `SocketIOHandler` 在触发事件时注入），其后是客户端发送的数据：

```php
use Larmias\WebSocketServer\SocketIO\Socket;

$io->on('joinRoom', function (Socket $socket, mixed $data) {
    $socket->getSid();        // Socket.IO 会话 ID（由 SidProvider 提供）
    $socket->getId();         // 底层连接 ID（int）
    $socket->getNamespace();  // 当前命名空间
    $socket->getConnection(); // 底层 ConnectionInterface
    $socket->getRequest();    // PSR-7 ServerRequestInterface
    $socket->getRoom();       // 当前房间的 RoomInterface
    $socket->isClosed();      // 是否已关闭
    $socket->close(): bool;   // 关闭连接

    $socket->join('room1');                 // 加入房间（可传数组）
    $socket->leave(['room1', 'room2']);     // 离开房间
});
```

`Socket` 同样 `use Emitter`，因此也能直接 `to()` / `in()` / `emit()` 推送消息。

## 房间

房间由 `RoomInterface` 管理，默认 `Room\Memory` 实现 `join(id, rooms)` / `leave(id, rooms)` / `getClients(room)`。加入房间后，推送时 `Pusher` 会把房间名解析为该房间内的所有 sid。

```php
$io->on('joinRoom', function (Socket $socket, mixed $data) {
    $socket->join($data);   // data 可为房间名字符串或数组
});

// 向房间广播
$io->in('room1')->emit('message', 'Hello room');
```

## 消息推送（Emitter）

`IO` 与 `Socket` 都通过 `Emitter` trait 获得推送能力，内部会创建一个 `PusherInterface` 实例：

| 方法 | 行为 |
|---|---|
| `to(...$values): PusherInterface` | 添加目标 sid/房间，并**自动排除当前 sid**（`except($this->getSid())`） |
| `in(...$values): PusherInterface` | 添加目标 sid/房间，**不排除**当前 sid |
| `emit(string $event, ...$data): void` | 向**当前 sid** 发送事件（IO 的 sid 为 -1，一般用于 Socket 回调内） |
| `getSid(): string` | 当前 sid（IO 为 -1 对应的值，Socket 为真实会话 ID） |

```php
// Socket 回调内：向房间其他人广播（to 自动排除自己）
$socket->to('room1')->emit('message', 'Hello others');

// 向房间所有人（包括自己）
$socket->in('room1')->emit('message', 'Hello all');

// 回复当前客户端
$socket->emit('reply', 'ok');
```

::: warning `to()` 与 `in()` 的区别
`Emitter::to()` 会额外调用 `except($this->getSid())` 排除当前连接，`in()` 不会。想「广播给除我之外的人」用 `to()`，想「连我也收到」用 `in()`。
:::

### Pusher

需要更精细控制时，可直接从容器解析 `PusherInterface`（默认 `Emitter\Pusher`）：

```php
use Larmias\WebSocketServer\Contracts\PusherInterface;

/** @var PusherInterface $pusher */
$pusher = $container->make(PusherInterface::class);
$pusher->to('sid-1', ['sid-2', 'room1']);  // 支持可变参数与数组
$pusher->in('room1');                       // in() 等价于 to()
$pusher->except('sid-3');                   // 排除（同样支持数组）
$pusher->emit('message', 'Hello');          // 发送事件消息
$pusher->push(['type' => 'custom']);        // 推送任意数据
$pusher->sendMessage('sid-4', $data);       // 直接发给指定 sid
```

`push()` 的解析规则：遍历目标，若房间中能查到客户端则用房间成员列表，否则把目标当作 sid；去重后逐个跳过 `except` 列表并发送。找不到连接时静默跳过。

## 数据包协议

Socket.IO 基于 Engine.IO 传输层，两层各有自己的包类型：

**Engine.IO（`EnginePacket`）**：`OPEN(0)` / `CLOSE(1)` / `PING(2)` / `PONG(3)` / `MESSAGE(4)` / `UPGRADE(5)` / `NOOP(6)`。

**Socket.IO（`Packet`）**：`OPEN(0)` / `CLOSE(1)` / `EVENT(2)` / `ACK(3)` / `CONNECT_ERROR(4)` / `BINARY_EVENT(5)` / `BINARY_ACK(6)`。

客户端发来 `EVENT` 包且带 `id` 时，服务端处理完会回一个 `ACK` 包（带相同 `id` 与返回值）。

## 心跳

`SocketIOHandler` 在 `onOpen()` 时把 `pingInterval` / `pingTimeout` 随 OPEN 包下发给客户端，并用定时器维护：

1. 每次收到 PING 重置超时定时器并回 PONG；
2. 超时未活动则 `close()`；
3. 连接关闭时清除 PING 相关定时器，并在所有命名空间触发 `disconnect`。

## 客户端

标准 Socket.IO 客户端即可连接：

```javascript
const socket = io('http://localhost:9602')

socket.on('connect', () => console.log('已连接'))
socket.on('message', data => console.log('收到消息:', data))
socket.emit('joinRoom', 'room1')
socket.emit('message', { user: 'u1', text: 'Hello' })
socket.disconnect()

// 连接命名空间
const chat = io('http://localhost:9602/chat')
```
