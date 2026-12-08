# Socket.IO

`larmias/websocket-server` 提供 WebSocket 服务与 Socket.IO 协议支持：命名空间、房间、事件系统与消息推送。它依赖[运行容器](/core/engine)提供底层 Worker。

## 安装与注册

```bash
composer require larmias/websocket-server
```

`WebSocketServerServiceProvider` 用 `bindIf` 注册以下默认绑定（均可覆盖）：

| 契约 | 默认实现 |
| --- | --- |
| `ConnectionManagerInterface` | `ConnectionManager` |
| `RoomInterface` | `Room\Memory`（内存房间） |
| `PusherInterface` | `Emitter\Pusher` |
| `HandlerInterface` | `SocketIO\SocketIOHandler` |
| `EventInterface` | `Event` |
| `SidProviderInterface` | `SidProvider\LocalSidProvider` |
| `EncoderInterface` | `SocketIO\Parser\Encoder` |

若容器中有注解组件，还会注册 `#[IONamespace]`、`#[Event]` 两个注解，由 `EventHandler` 处理。

## 启动服务器

把 WebSocket Worker 加入运行容器（见 `tests/WebSocketServer/server.php`）：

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

- Worker 类型用 `WorkerType::WEBSOCKET_SERVER`；
- 事件在 `ON_WORKER_START` 回调中通过 `IO::of()` 注册；
- `EventInterface::ON_CONNECT` = `'connect'`、`ON_DISCONNECT` = `'disconnect'` 是内置事件；**没有 `connection` 事件**。

心跳间隔与超时读取 `config('websocket.ping_interval')` / `config('websocket.ping_timeout')`（毫秒），默认 `2500` / `6000`。

## 事件监听

`IO::of(string $nsp = '/')` 返回指定命名空间的 `IO` 实例：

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

::: warning 同名事件只保留一个处理器
`on()` 以「命名空间 + 事件名」为键保存处理器，重复注册同一事件会覆盖先前处理器。
:::

### 注解方式

```php
use Larmias\WebSocketServer\Annotation\IONamespace;
use Larmias\WebSocketServer\Annotation\Event;

#[IONamespace('/chat')]          // 构造参数为命名空间
class ChatHandler
{
    #[Event]                     // 不传参时事件名取方法名 onConnect
    public function onConnect(Socket $socket) { /* ... */ }

    #[Event('message')]          // 显式指定事件名
    public function handleMessage(Socket $socket, mixed $data) { /* ... */ }
}
```

未标注 `#[IONamespace]` 的类，其事件注册到默认命名空间 `/`。

## Socket 连接

事件回调的第一个参数是 `Socket` 实例，其后是客户端发送的数据：

```php
use Larmias\WebSocketServer\SocketIO\Socket;

$io->on('joinRoom', function (Socket $socket, mixed $data) {
    $socket->getSid();        // Socket.IO 会话 ID
    $socket->getId();         // 底层连接 ID（int）
    $socket->getNamespace();  // 当前命名空间
    $socket->getConnection(); // 底层 ConnectionInterface
    $socket->getRequest();    // PSR-7 ServerRequestInterface
    $socket->getRoom();       // 当前房间的 RoomInterface
    $socket->isClosed();      // 是否已关闭
    $socket->close(): bool;   // 关闭连接

    $socket->join('room1');                 // 加入房间，可传字符串或数组
    $socket->leave(['room1', 'room2']);     // 离开房间
});
```

默认的 `LocalSidProvider` 中，sid 就是连接 ID 的字符串形式。`Socket` 也可直接用 `to()` / `in()` / `emit()` 推送消息。

## 房间

房间由 `RoomInterface` 管理，提供 `join(id, rooms)` / `leave(id, rooms)` / `getClients(room)`。默认 `Room\Memory` 为内存实现；另有基于 Redis 的 `Room\Redis`（需容器提供 `RedisFactoryInterface`）。内存实现中字符串房间名按逗号分隔。

```php
$io->on('joinRoom', function (Socket $socket, mixed $data) {
    $socket->join($data);
});

// 向房间广播
$io->in('room1')->emit('message', 'Hello room');
```

## 消息推送

`IO` 与 `Socket` 都提供以下推送方法：

| 方法 | 行为 |
| --- | --- |
| `to(...$values): PusherInterface` | 指定目标 sid/房间，并**排除当前连接** |
| `in(...$values): PusherInterface` | 指定目标 sid/房间，**不排除**当前连接 |
| `emit(string $event, ...$data): void` | 向**当前连接**发送事件 |
| `getSid(): string` | 当前 sid |

```php
// 向房间其他人广播（to 自动排除自己）
$socket->to('room1')->emit('message', 'Hello others');

// 向房间所有人（包括自己）
$socket->in('room1')->emit('message', 'Hello all');

// 回复当前客户端
$socket->emit('reply', 'ok');
```

::: warning `to()` 与 `in()` 的区别
`to()` 会额外排除当前连接，`in()` 不会。想「广播给除我之外的人」用 `to()`，想「连我也收到」用 `in()`。
:::

`PusherInterface` 还提供 `except(...$values)` 用于排除指定 sid；`to()` / `in()` 的多个目标会去重，房间名会被解析为房间内的所有成员。客户端发送带 `id` 的 `EVENT` 包时，服务端处理器返回值会作为 `ACK` 包回传。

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
