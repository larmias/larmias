# Socket.IO

Socket.IO 是一个基于 WebSocket 的实时通信库，提供了命名空间、房间、事件系统等功能，支持双向通信和实时数据推送。

## 安装与配置

### 安装

```bash
composer require larmias/websocket-server
```

### 配置

```php
// config/websocket.php
return [
    'host' => '0.0.0.0',
    'port' => 9501,
    'handler' => \Larmias\WebSocketServer\SocketIO\SocketIOHandler::class,
    'settings' => [
        'ping_interval' => 25000,
        'ping_timeout' => 60000,
    ],
];
```

## 基本概念

### Socket.IO 架构

Socket.IO 由以下核心组件组成：

1. **SocketIOHandler**：Socket.IO 处理器，处理连接、消息、关闭等事件
2. **IO**：Socket.IO 实例，用于创建命名空间和监听事件
3. **Socket**：Socket 实例，代表一个客户端连接
4. **SocketIOCollector**：Socket.IO 收集器，管理房间
5. **Emitter**：发射器，提供消息发送功能
6. **Pusher**：推送器，用于向指定客户端或房间发送消息
7. **Server**：WebSocket 服务器，处理连接、消息、关闭事件

### 数据包类型

#### Engine.IO 数据包

- **OPEN (0)**：连接打开
- **CLOSE (1)**：连接关闭
- **PING (2)**：心跳检测
- **PONG (3)**：心跳响应
- **MESSAGE (4)**：消息数据
- **UPGRADE (5)**：升级连接
- **NOOP (6)**：空操作

#### Socket.IO 数据包

- **OPEN (0)**：连接打开
- **CLOSE (1)**：连接关闭
- **EVENT (2)**：事件消息
- **ACK (3)**：确认消息
- **CONNECT_ERROR (4)**：连接错误
- **BINARY_EVENT (5)**：二进制事件
- **BINARY_ACK (6)**：二进制确认

## 基本使用

### 创建 Socket.IO 服务器

```php
use Larmias\WebSocketServer\SocketIO\SocketIOHandler;
use Larmias\Engine\WorkerConfig;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\Constants\Event;

$workerConfig = WorkerConfig::build([
    'name' => 'websocket',
    'type' => WorkerType::WEBSOCKET_SERVER,
    'host' => '0.0.0.0',
    'port' => 9501,
    'handler' => SocketIOHandler::class,
    'settings' => [
        'ping_interval' => 25000,
        'ping_timeout' => 60000,
    ],
    'callbacks' => [
        Event::ON_WORKER_START => [Server::class, 'onWorkerStart'],
        Event::ON_OPEN => [Server::class, 'onOpen'],
        Event::ON_MESSAGE => [Server::class, 'onMessage'],
        Event::ON_CLOSE => [Server::class, 'onClose'],
    ],
]);

$kernel->addWorker($workerConfig);
```

### 使用 IO 实例

```php
use Larmias\WebSocketServer\SocketIO\IO;

// 获取默认命名空间
$io = IO::of('/');

// 获取指定命名空间
$chatIO = IO::of('/chat');

// 监听事件
$io->on('connection', function ($socket) {
    echo "客户端连接: " . $socket->getId() . PHP_EOL;
});

$io->on('message', function ($socket, $data) {
    echo "收到消息: " . json_encode($data) . PHP_EOL;
});

// 发送事件
$io->emit('welcome', '欢迎连接到服务器');
```

### 使用 Socket 实例

```php
use Larmias\WebSocketServer\SocketIO\Socket;

// Socket 实例在事件回调中自动注入
$io->on('connection', function (Socket $socket) {
    // 获取连接 ID
    $id = $socket->getId();
    echo "连接 ID: " . $id . PHP_EOL;

    // 获取命名空间
    $nsp = $socket->getNamespace();
    echo "命名空间: " . $nsp . PHP_EOL;

    // 获取连接对象
    $connection = $socket->getConnection();

    // 获取请求对象
    $request = $socket->getRequest();

    // 加入房间
    $socket->join('room1');

    // 离开房间
    $socket->leave('room1');

    // 关闭连接
    $socket->close();
});
```

## 命名空间

### 创建命名空间

```php
use Larmias\WebSocketServer\SocketIO\IO;

// 创建聊天命名空间
$chatIO = IO::of('/chat');

// 创建游戏命名空间
$gameIO = IO::of('/game');

// 监听命名空间事件
$chatIO->on('connection', function ($socket) {
    echo "聊天室连接: " . $socket->getId() . PHP_EOL;
});

$gameIO->on('connection', function ($socket) {
    echo "游戏连接: " . $socket->getId() . PHP_EOL;
});
```

### 使用注解定义命名空间

```php
use Larmias\WebSocketServer\Annotation\IONamespace;

#[IONamespace('/chat')]
class ChatHandler
{
    public function onConnection($socket)
    {
        echo "客户端连接到聊天室" . PHP_EOL;
    }
}
```

## 房间管理

### 加入房间

```php
use Larmias\WebSocketServer\SocketIO\Socket;

$io->on('connection', function (Socket $socket) {
    // 加入单个房间
    $socket->join('room1');

    // 加入多个房间
    $socket->join(['room1', 'room2', 'room3']);

    echo "已加入房间" . PHP_EOL;
});
```

### 离开房间

```php
$io->on('disconnect', function (Socket $socket) {
    // 离开单个房间
    $socket->leave('room1');

    // 离开多个房间
    $socket->leave(['room1', 'room2']);

    echo "已离开房间" . PHP_EOL;
});
```

### 向房间发送消息

```php
$io->on('message', function (Socket $socket, $data) {
    // 向指定房间发送消息
    $io->to('room1')->emit('message', $data);

    // 向多个房间发送消息
    $io->to(['room1', 'room2'])->emit('message', $data);

    // 向房间内除当前连接外的所有连接发送消息
    $io->to('room1')->except($socket->getSid())->emit('message', $data);
});
```

## 事件系统

### 监听事件

```php
use Larmias\WebSocketServer\SocketIO\IO;

// 监听连接事件
$io->on('connection', function ($socket) {
    echo "客户端连接" . PHP_EOL;
});

// 监听断开连接事件
$io->on('disconnect', function ($socket) {
    echo "客户端断开连接" . PHP_EOL;
});

// 监听自定义事件
$io->on('message', function ($socket, $data) {
    echo "收到消息: " . json_encode($data) . PHP_EOL;
});

// 监听带多个参数的事件
$io->on('chat', function ($socket, $user, $message) {
    echo "用户 {$user} 发送消息: {$message}" . PHP_EOL;
});
```

### 使用注解监听事件

```php
use Larmias\WebSocketServer\Annotation\Event;
use Larmias\WebSocketServer\Annotation\IONamespace;

#[IONamespace('/chat')]
class ChatHandler
{
    #[Event('connection')]
    public function onConnection($socket)
    {
        echo "客户端连接到聊天室" . PHP_EOL;
    }

    #[Event('message')]
    public function onMessage($socket, $data)
    {
        echo "收到消息: " . json_encode($data) . PHP_EOL;
    }

    #[Event('disconnect')]
    public function onDisconnect($socket)
    {
        echo "客户端断开连接" . PHP_EOL;
    }
}
```

### 发送事件

```php
use Larmias\WebSocketServer\SocketIO\IO;

// 向所有连接发送事件
$io->emit('message', 'Hello, World!');

// 向指定连接发送事件
$io->to('socket-id')->emit('message', 'Private message');

// 向房间发送事件
$io->to('room1')->emit('message', 'Room message');

// 向多个房间发送事件
$io->to(['room1', 'room2'])->emit('message', 'Broadcast message');

// 发送带多个参数的事件
$io->emit('chat', 'user1', 'Hello, everyone!');
```

## 消息推送

### 使用 Emitter

```php
use Larmias\WebSocketServer\SocketIO\IO;

$io = IO::of('/');

// 向指定连接发送
$io->to('socket-id')->emit('message', 'Hello');

// 向房间发送
$io->in('room1')->emit('message', 'Room message');

// 排除指定连接
$io->to('room1')->except('socket-id')->emit('message', 'Broadcast');

// 向自己发送
$io->emit('message', 'To myself');
```

### 使用 Pusher

```php
use Larmias\WebSocketServer\Emitter\Pusher;

$pusher = new Pusher($connectionManager, $encoder, $sidProvider, $room);

// 添加目标
$pusher->to('socket-id');
$pusher->to(['socket-id1', 'socket-id2']);
$pusher->to('room1');

// 排除目标
$pusher->except('socket-id');
$pusher->except(['socket-id1', 'socket-id2']);

// 发送事件
$pusher->emit('message', 'Hello, World!');

// 直接推送数据
$pusher->push(['type' => 'custom', 'data' => 'value']);
```

## 连接管理

### 获取连接信息

```php
use Larmias\WebSocketServer\SocketIO\Socket;

$io->on('connection', function (Socket $socket) {
    // 获取连接 ID
    $id = $socket->getId();
    echo "连接 ID: " . $id . PHP_EOL;

    // 获取 Socket.IO ID
    $sid = $socket->getSid();
    echo "Socket.IO ID: " . $sid . PHP_EOL;

    // 获取命名空间
    $nsp = $socket->getNamespace();
    echo "命名空间: " . $nsp . PHP_EOL;

    // 获取连接对象
    $connection = $socket->getConnection();

    // 获取请求对象
    $request = $socket->getRequest();
    $uri = $request->getUri();
    echo "请求 URI: " . $uri . PHP_EOL;

    // 检查连接状态
    if ($socket->isClosed()) {
        echo "连接已关闭" . PHP_EOL;
    }
});
```

### 关闭连接

```php
$io->on('disconnect', function (Socket $socket) {
    // 关闭连接
    $socket->close();

    echo "连接已关闭" . PHP_EOL;
});
```

## 心跳检测

Socket.IO 自动处理心跳检测，配置参数：

```php
'settings' => [
    // 心跳间隔（毫秒）
    'ping_interval' => 25000,
    // 心跳超时（毫秒）
    'ping_timeout' => 60000,
],
```

心跳检测流程：

1. 服务器定期发送 PING 包
2. 客户端响应 PONG 包
3. 如果超时未收到 PONG，服务器关闭连接

## 实际应用

### 聊天室

```php
use Larmias\WebSocketServer\SocketIO\IO;

$chatIO = IO::of('/chat');

// 连接事件
$chatIO->on('connection', function ($socket) {
    // 加入默认房间
    $socket->join('lobby');

    // 通知其他用户
    $socket->broadcast->emit('user-joined', $socket->getSid());
});

// 消息事件
$chatIO->on('message', function ($socket, $data) {
    // 广播消息到房间
    $chatIO->to('lobby')->emit('message', [
        'user' => $data['user'],
        'message' => $data['message'],
        'time' => date('Y-m-d H:i:s'),
    ]);
});

// 断开连接事件
$chatIO->on('disconnect', function ($socket) {
    // 通知其他用户
    $chatIO->to('lobby')->emit('user-left', $socket->getSid());
});
```

### 实时通知

```php
use Larmias\WebSocketServer\SocketIO\IO;

$notificationIO = IO::of('/notification');

// 连接事件
$notificationIO->on('connection', function ($socket) {
    // 加入用户房间
    $userId = $socket->getRequest()->getQueryParams()['user_id'];
    $socket->join('user-' . $userId);

    echo "用户 {$userId} 已连接" . PHP_EOL;
});

// 发送通知
function sendNotification(string $userId, string $message): void
{
    $notificationIO->to('user-' . $userId)->emit('notification', [
        'message' => $message,
        'time' => date('Y-m-d H:i:s'),
    ]);
}

// 使用示例
sendNotification('123', '您有新的消息');
```

### 在线状态

```php
use Larmias\WebSocketServer\SocketIO\IO;

$statusIO = IO::of('/status');

// 连接事件
$statusIO->on('connection', function ($socket) {
    // 加入在线用户房间
    $userId = $socket->getRequest()->getQueryParams()['user_id'];
    $socket->join('online-users');

    // 广播上线通知
    $statusIO->to('online-users')->emit('user-online', [
        'user_id' => $userId,
        'time' => date('Y-m-d H:i:s'),
    ]);
});

// 断开连接事件
$statusIO->on('disconnect', function ($socket) {
    // 广播下线通知
    $userId = $socket->getRequest()->getQueryParams()['user_id'];
    $statusIO->to('online-users')->emit('user-offline', [
        'user_id' => $userId,
        'time' => date('Y-m-d H:i:s'),
    ]);
});
```

### 多房间管理

```php
use Larmias\WebSocketServer\SocketIO\Socket;

$io->on('connection', function (Socket $socket) {
    // 获取用户信息
    $userId = $socket->getRequest()->getQueryParams()['user_id'];
    $userType = $socket->getRequest()->getQueryParams()['user_type'];

    // 根据用户类型加入不同房间
    if ($userType === 'admin') {
        $socket->join(['admin-room', 'all-users']);
    } else {
        $socket->join(['user-room', 'all-users']);
    }

    // 加入用户个人房间
    $socket->join('user-' . $userId);
});

// 向管理员发送通知
$io->to('admin-room')->emit('admin-notification', '重要通知');

// 向所有用户广播
$io->to('all-users')->emit('broadcast', '系统公告');

// 向指定用户发送
$io->to('user-123')->emit('private-message', '私人消息');
```

## 客户端使用

### JavaScript 客户端

```javascript
// 连接到服务器
const socket = io('http://localhost:9501')

// 监听连接事件
socket.on('connect', () => {
  console.log('已连接到服务器')
})

// 监听消息事件
socket.on('message', (data) => {
  console.log('收到消息:', data)
})

// 发送消息
socket.emit('message', {
  user: 'user1',
  message: 'Hello, World!',
})

// 加入房间
socket.emit('join', 'room1')

// 离开房间
socket.emit('leave', 'room1')

// 断开连接
socket.disconnect()
```

### 连接到命名空间

```javascript
// 连接到聊天命名空间
const chatSocket = io('http://localhost:9501/chat')

// 监听连接事件
chatSocket.on('connect', () => {
  console.log('已连接到聊天室')
})

// 发送聊天消息
chatSocket.emit('message', {
  user: 'user1',
  message: 'Hello!',
})
```