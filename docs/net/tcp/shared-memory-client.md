# 共享内存客户端

共享内存客户端连接[共享内存服务端](./shared-memory.md)，提供字符串、队列、频道操作。基于 `larmias/client` 的 TCP 客户端实现，支持连接池、协议帧和密码认证。

## 创建客户端

`ClientFactory` 从 `config('shared_memory.client')` 读取配置，提供两个工厂方法：

```php
use Larmias\SharedMemory\Client;
use Larmias\SharedMemory\Client\ClientFactory;

/** @var ClientFactory $factory */
$factory = $container->get(ClientFactory::class);

// 门面 Client：内部延迟解析一个代理连接，业务调用最方便
$client = new Client($factory);
$client->set('key', 'value');

// 原始连接（Connection，继承 TcpClient）
$connection = $factory->make();

// 代理连接（Proxy\Connection，带连接池与上下文）
$proxy = $factory->makeProxy();
```

三者的关系：

- **`Client`**：只有 `getConnection(): Proxy\Connection` 和 `__call()`；所有业务方法（如 `set()`）都转发给代理连接；
- **`Connection`**：真正的 TCP 连接，继承 `Larmias\Client\TcpClient`，通过 `Str` / `Queue` / `Channel` 三个 trait 提供业务方法；
- **`Proxy\Connection`**：从 `ClientPool` 取连接并转发；`select` 操作会在当前协程上下文中复用同一连接（保证数据库选择生效），其它调用结束即归还连接池。

## 配置

发布配置 `src/shared-memory/publish/shared_memory.php`（应用里 `config/shared_memory.php`）：

```php
use Larmias\Codec\Protocol\FrameProtocol;

return [
    'client' => [
        'host' => '127.0.0.1',
        'port' => 2000,
        'timeout' => 3,
        'event' => [],
        'async' => false,
        'ping_interval' => 30000,
        'auto_connect' => true,
        'break_reconnect' => true,
        'password' => '',
        'select' => 'default',
        'protocol' => FrameProtocol::class,   // 必配，需与服务端一致
        // 使用连接池时（可选）：
        'pool' => [
            'min_active' => 1,
            'max_active' => 10,
            'wait_timeout' => 3.0,
            'heartbeat' => 0.0,
            'max_idle_time' => 60.0,
            'max_lifetime' => 0.0,
        ],
    ],
];
```

注意几点：

- `protocol` 默认 `FrameProtocol`，**必须与服务端一致**，否则粘包；
- 连接池的键是 `wait_timeout` / `heartbeat` / `max_idle_time` / `max_lifetime`，不是旧文档里的 `max_wait_time` / `reconnect`；
- 认证与选库由 `onConnectAfter()` 在连接建立后自动执行：配置了 `password` 就 `auth()`，`select` 非 `default` 就 `select()`；
- 直连 `make()` 的连接若 `auto_connect=true` 会自动连接；池化连接（`makeProxy()`）内部强制关闭自动连接与断线重连，由池管理。

## 连接管理

```php
use Larmias\SharedMemory\Client\Connection;

// 直连（示例取自测试）
$client = new Connection(['password' => '123456', 'auto_connect' => true]);
$client->connect();                 // 连接服务端
$client->isConnected();             // 是否已连接
$client->auth('password');          // 认证（直连时通常已由 onConnectAfter 完成）
$client->select('database_name');   // 选择数据库
$client->ping();                    // 心跳，bool
$client->close();                   // 关闭
```

## 字符串操作

```php
$client->set('name', 'Larmias');        // bool
$name = $client->get('name');           // mixed
$value = $client->get('missing', 'default'); // 带默认值
$client->del('name');                   // bool
$client->exists('name');                // bool
$client->incr('counter');               // int|false（默认步长 1）
$client->incr('counter', 5);
$client->decr('counter', 2);
$client->clear();                       // bool 清空
$count = $client->count();              // ?int 键数量
```

## 队列操作

```php
$client->enqueue('task_queue', 'task_1');   // bool
$client->dequeue('task_queue');             // ?string，空队列返回 null
$client->qeIsEmpty('task_queue');           // bool
$count = $client->qeCount('task_queue');    // int
```

::: tip 方法名
队列的判定/计数方法就是 `qeIsEmpty()` / `qeCount()`（来自 `Client\Command\Queue` trait），不是 `isEmpty()` / `count()`。
:::

消费者回调通过 `Client\Queue` 封装。它继承 `AsyncCommand`，**构造参数是连接选项数组**（会自建一条独立的异步连接），不是 `ClientFactory`：

```php
use Larmias\SharedMemory\Client\Queue;

$queue = new Queue([
    'host' => '127.0.0.1',
    'port' => 2000,
    'password' => '123456',
]);
$queue->addConsumer('task_queue', function ($data) {
    // 处理任务
});
$queue->delConsumer('task_queue');
$queue->hasConsumer('task_queue');   // 返回 bool（命令是否发出）
$queue->close();                     // 用毕关闭异步连接
```

## 频道操作

发布消息（直接转发到 `Client\Command\Channel::publish`）：

```php
$client->publish('news', 'Hello');
$client->publish(['news', 'updates'], 'New update');
```

订阅/退订的回调方式通过 `Client\Channel` 封装。与 `Client\Queue` 一样，它继承 `AsyncCommand`，构造参数是连接选项数组：

```php
use Larmias\SharedMemory\Client\Channel;

$channel = new Channel([
    'host' => '127.0.0.1',
    'port' => 2000,
    'password' => '123456',
]);
$channel->subscribe(['news', 'updates'], function ($message) { /* ... */ });
$channel->unsubscribe('news');
$channel->channels(function ($channels) { print_r($channels); });
$channel->unsubscribeAll();
$channel->close();
```

这些方法返回 `bool`（命令是否发送成功），消息通过回调异步接收。`publish()` 在此类里也是异步版本（只发送不等响应）。

## 底层命令

需要直接发命令时：

```php
$client->sendCommand('str:set', ['key', 'value']);  // bool：只发送
$result = $client->command('str:get', ['key']);      // ?Result：发送并读取响应
$result = $client->read();                           // ?Result：读下一条响应

if ($result && $result->success) {
    echo $result->data;
}
```

`Message\Result` 有 `data`（mixed）与 `success`（bool）两个公开属性，以及 `toArray()` / `toString()` / `parse()`。

底层连接会自动包装命令为 `{"name":"...","args":[...]}` 文本帧；业务方法（`set`/`get`/`enqueue` 等）都是对 `command('str:xxx'/'queue:xxx'/'channel:xxx', ...)` 的封装。

## 异步命令

`Client\Command\AsyncCommand` 是异步命令的**抽象基类**（不能直接实例化），构造参数为连接选项数组。它会强制 `async=true`、`sync_notify=false`，并在连接建立后监听 `EVENT_DATA`，把 `Result` 中带 `type` 字段的数据分发给子类的 `onMessage(array $data)`。

内置的 `Client\Queue` 与 `Client\Channel` 就是它的两个子类（见上文）。需要自定义异步消费时继承它并实现 `onMessage()`，用毕调用 `close()` 销毁连接。

## 连接池

`Client::getConnection()` 返回的是 `Proxy\Connection`，它内部用 `ClientPool` 管理 `ClientConnection`：

- 每次调用业务方法时从池中取连接，调用结束 `release()` 归还；
- `select` 是例外：代理会把该连接绑定到当前上下文，保证同一协程内后续操作仍在选中的数据库上，并在协程结束时归还；
- 池配置见上文 `pool` 键。

## 错误处理

`Larmias\SharedMemory\Exceptions\ClientException` 表示客户端错误（如命令失败）；网络异常来自底层 `TcpClient`。建议在使用前检查连接状态：

```php
if (!$client->isConnected()) {
    $client->connect();
}
```
