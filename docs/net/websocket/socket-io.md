# Socket.IO

`larmias/websocket-server` 提供 WebSocket 服务与 Socket.IO 协议支持：命名空间、房间、事件系统与消息推送。它依赖[运行容器](/core/engine)提供底层 Worker。

默认支持 Socket.IO 4.x（Engine.IO 4 协议，WebSocket 文本传输）；如需兼容 2.x 客户端，可显式开启 `websocket.allow_eio3`。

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

### 配置项

心跳与协议配置读取 `config('websocket.*')`（毫秒），无论容器是否绑定 `ConfigInterface`，默认值保持一致：

| 配置键 | 默认值 | 说明 |
| --- | --- | --- |
| `websocket.ping_interval` | `2500` | EIO4 服务端发送 `PING` 的间隔；EIO3 兼容模式下作为客户端心跳超时基准 |
| `websocket.ping_timeout` | `6000` | EIO4 等待 `PONG` 的超时；EIO3 兼容模式下与 `ping_interval` 相加作为心跳超时 |
| `websocket.max_payload` | `1000000` | EIO4 握手响应中声明的 `maxPayload` |
| `websocket.allow_eio3` | `false` | 是否允许 `EIO=3` 的旧客户端；为 `false` 时发送 Engine.IO close 并关闭连接 |

### 握手、心跳与命名空间

- 握手时从请求查询参数读取 `EIO` 版本（`$connection->getRequest()->query('EIO')`），缺省按 `4` 处理。
- EIO4 握手 JSON 返回 `sid`、`upgrades: []`（当前已直接使用 WebSocket，不声明升级项）、`pingInterval`、`pingTimeout`、`maxPayload`。
- EIO4 连接建立后**不会自动连接根命名空间**，需等待客户端发送各命名空间的 `CONNECT` 包后再响应连接确认、登记该命名空间并触发 `connect` 回调；未注册且非根的命名空间返回 `CONNECT_ERROR`；未连接命名空间的业务事件会被忽略。
- EIO4 心跳由服务端按 `ping_interval` 定时发送 `PING` 并等待 `PONG`，超过 `ping_timeout` 未收到则关闭连接；关闭或异常时取消全部定时器，重复关闭幂等。
- 开启 `websocket.allow_eio3` 后，`EIO=3` 客户端保持旧行为：握手 `upgrades: ['websocket']`、自动连接根命名空间、客户端发送 `PING` 服务端回 `PONG`。关闭开关时收到 `EIO=3` 会被拒绝并断开连接。
- 客户端发送 `DISCONNECT` 包只退出对应命名空间（清理该命名空间的房间、状态并触发 `disconnect`），不会关闭底层 WebSocket；`$socket->close()` 才会关闭整条底层连接（所有命名空间）。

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

### 事件参数与 ACK

- 事件名之后的参数按原列表边界依次传给处理器：第一个参数固定为 `Socket`，其后每个事件参数对应一个处理器参数；对象/关联数组、嵌套数组与 `null` 都作为单个参数保留，不会被展开或强转。
- 只声明单个业务参数的既有处理器保持兼容（事件多个参数时忽略多余参数）。
- 客户端发送带 `id` 的 `EVENT` 包时，处理器返回值会以 `ACK` 包回传并保留原 `id` 与命名空间：
  - 返回 `null` 编码为 `[]`；
  - 返回列表数组直接作为 ACK 参数列表；
  - 其他返回值（标量、关联数组、对象等）包装成单元素数组。
- 包类型越界、JSON 解析失败、事件结构非法、ACK 缺少 `id` 或不支持的二进制包类型都会进入统一的协议错误处理：返回 `CONNECT_ERROR` 并关闭连接。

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

事件回调的第一个参数是 `Socket` 实例，其后是客户端发送的事件参数（按顺序逐个传入）：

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
    $socket->close(): bool;   // 关闭底层 WebSocket 连接（所有命名空间）

    $socket->join('room1');                 // 加入房间，可传字符串或数组
    $socket->leave(['room1', 'room2']);     // 离开房间
});

$io->on('multi', function (Socket $socket, string $action, mixed $payload, mixed $extra = null) {
    // 客户端多参数事件按顺序传入
});
```

默认的 `LocalSidProvider` 中，sid 就是连接 ID 的字符串形式。`Socket` 也可直接用 `to()` / `in()` / `emit()` 推送消息，出站事件会保留当前命名空间（编码为 `/nsp,` 形式）。

## 房间

房间由 `RoomInterface` 管理，提供 `join(id, rooms)` / `leave(id, rooms)` / `getClients(room)`。默认 `Room\Memory` 为内存实现；另有基于 Redis 的 `Room\Redis`（需容器提供 `RedisFactoryInterface`）。

- 字符串房间参数表示**单个房间名**（Socket.IO 语义，不再按逗号拆分），多个房间请使用数组，如 `join(['room1', 'room2'])`；`Memory` 与 `Redis` 实现语义一致。
- 每个命名空间下连接加入的房间都会被跟踪；退出命名空间或连接关闭时，会清理该连接在该命名空间加入的全部房间成员关系，且内存实现会删除空房间数组。
- 内存实现按命名空间隔离房间；Redis 实现的键包含命名空间：`{prefix}:{nsp}:rooms:{room}` 与 `{prefix}:{nsp}:fds:{sid}`（默认 `prefix` 为 `larmias_ws`）。升级键格式后请排空旧连接或让客户端重连以重新建立房间成员关系。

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
| `to(...$values): PusherInterface` | 指定目标房间或 sid，并**排除当前连接**；先按房间查找，无该房间成员时回退为精确匹配的本地 sid |
| `in(...$values): PusherInterface` | 仅按房间查找目标，**不会回退为 sid**，**不排除**当前连接 |
| `emit(string $event, ...$data): void` | 向**当前连接**发送事件（保留当前命名空间） |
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
`to()` 会额外排除当前连接，并在房间不存在成员时回退为本地 sid；`in()` 只按房间查找。想「广播给除我之外的人」用 `to()`，想「连我也收到」用 `in()`。
:::

::: warning 推送范围限制
`Pusher` 只向**当前 Worker 进程内**的连接发送数据，不包含跨 Worker 广播（跨 Worker 广播尚未实现）：

- 空房间名不会被当作 sid 查找；
- `to()` 回退 sid 时必须通过 `SidProviderInterface::isLocal()` 与 `getSid(getId($sid)) === $sid` 精确校验，像 `1abc` 这类不精确值不会误发到 ID 为 `1` 的连接；
- `isLocal()` 返回 `false` 或无法精确往返映射的 SID 会被跳过；Redis 房间中其他 Worker 的 SID 也遵循此限制（当前仅 `LocalSidProvider` 支持本地精确推送，部署多 Worker 时请结合带 Worker 标识的 `SidProvider` 使用，并注意本地 SID 碰撞限制）。
:::

`PusherInterface` 还提供 `except(...$values)` 用于排除指定 sid；`to()` / `in()` 的多个目标会去重，房间名会被解析为房间内的所有成员。客户端发送带 `id` 的 `EVENT` 包时，服务端处理器返回值会作为 `ACK` 包回传（保留原 `id` 与命名空间）。

## 客户端

Socket.IO 4.x 客户端可直接连接（示例显式使用 WebSocket 传输）：

```javascript
const socket = io('http://localhost:9602', { transports: ['websocket'] })

socket.on('connect', () => console.log('已连接'))
socket.on('message', data => console.log('收到消息:', data))
socket.emit('joinRoom', 'room1')
socket.emit('message', { user: 'u1', text: 'Hello' })
socket.disconnect()

// 连接命名空间
const chat = io('http://localhost:9602/chat', { transports: ['websocket'] })
```

旧版 Socket.IO 2.x 客户端需要开启 `websocket.allow_eio3 = true` 才能连接；未开启时服务端会拒绝并关闭连接。本模块当前覆盖直接 WebSocket 文本连接与 JSON 事件，轮询传输、传输升级与二进制附件暂不支持。
