# 共享内存客户端

共享内存客户端连接[共享内存服务端](./shared-memory.md)，提供字符串、队列、频道操作。基于 `larmias/client` 的 TCP 客户端实现，支持连接池、协议帧和密码认证。

## 创建客户端

```php
use Larmias\SharedMemory\Client;
use Larmias\SharedMemory\Client\ClientFactory;

/** @var ClientFactory $factory */
$factory = $container->get(ClientFactory::class);

// 门面 Client：业务调用最方便，业务方法转发给代理连接
$client = new Client($factory);
$client->set('key', 'value');

// 直连 Connection（继承 TcpClient）
$connection = $factory->make();

// 代理连接（带连接池）
$proxy = $factory->makeProxy();
```

`Client` 是最常用的入口：`getConnection()` 返回代理连接，其余业务方法（如 `set()`）都转发给它。直连 `Connection` 与代理连接都提供相同的业务方法。

## 配置

发布配置 `src/shared-memory/publish/shared_memory.php`（应用里 `config/shared_memory.php`）：

```php
use Larmias\Codec\Protocol\FrameProtocol;

return [
    'client' => [
        'host' => '127.0.0.1',
        'port' => 2000,
        'timeout' => 3,
        'recv_timeout' => 3.0,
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

- `protocol` 默认 `FrameProtocol`，**必须与服务端一致**，否则粘包；
- `recv_timeout` 为同步读取响应超时（秒），默认 `3.0`，避免服务端异常时永久阻塞；
- 配置了 `password` 时连接后自动 `auth()`，`select` 非 `default` 时自动 `select()`；
- `auto_connect = true` 时直连会自动连接；使用代理连接（连接池）时由池管理连接；
- 连接池键为 `min_active` / `max_active` / `wait_timeout` / `heartbeat` / `max_idle_time` / `max_lifetime`。

## 连接管理

```php
use Larmias\SharedMemory\Client\Connection;

$client = new Connection(['password' => '123456', 'auto_connect' => true]);
$client->connect();                 // 连接服务端
$client->isConnected();             // 是否已连接
$client->auth('password');          // 认证
$client->select('database_name');   // 选择数据库
$client->ping();                    // 心跳，bool
$client->close();                   // 关闭
```

异步连接（`Queue`/`Channel` 内部使用）的 `ping()` 只发送心跳、不等待响应，响应交给事件回调处理，避免抢占推送消息。

### 并发读取与推送共存

底层 `recv()` 支持 `match` 选项：只有匹配的帧才交给当前读取者，其余帧走 `EVENT_DATA` 订阅（没有订阅者时按拉取模式丢弃）。不传 `match` 时保持原有的先到先得语义。

```php
use Larmias\Client\Constants;

$client->on(Constants::EVENT_DATA, function ($frame) {
    // 推送帧（订阅消息、队列投递等）
});

// 只认自己这单的响应：不会被推送帧或别人的响应顶掉
$frame = $client->recv([
    'timeout' => 3,
    'match' => fn ($item) => str_contains((string) $item, '"id":"' . $requestId . '"'),
]);

// Connection::read() 会把帧解析成 Result，可直接按请求 id 匹配
$result = $client->read(fn ($result) => $result->id === $requestId);
```

- 同一连接上并发发请求、或请求与推送混跑时**必须**传 `match`，否则先注册的读取者会拿到下一帧；`sendAndRecv()` 在同步模式下可传 `['match' => ...]`；
- 匹配器抛异常按“不匹配”处理，不会打断读取循环；
- 读取超时后该请求的迟到响应不会再污染其它请求，但会以 `EVENT_DATA` 出现；此时不建议继续复用这条连接，`destroy()` 后重建更安全；
- `match` 只适用于可按帧独立判断的协议（帧协议、JSON 等），HTTP chunked 这类流式协议不适用。

## 字符串操作

```php
$client->set('name', 'Larmias');             // bool
$client->setex('name', 'Larmias', 60);       // bool 设置值并指定 TTL（秒）
$client->expire('name', 60);                 // bool 为已有键设置 TTL，ttl <= 0 删除
$ttl = $client->ttl('name');                 // ?int：-2 不存在，-1 无过期，其余为剩余秒数
$name = $client->get('name');                // mixed
$value = $client->get('missing', 'default'); // 带默认值
$client->del('name');                        // bool
$client->exists('name');                     // bool
$client->incr('counter');                    // int|false，默认步长 1
$client->incr('counter', 5);
$client->decr('counter', 2);
$client->clear();                            // bool 清空
$count = $client->count();                   // ?int 键数量
```

`set()` 会清除键上已有的 TTL，`incr()` / `decr()` 会保留 TTL；`ttl()` 通信失败返回 `null`。

## 队列操作

```php
$client->enqueue('task_queue', 'task_1');   // bool
$client->dequeue('task_queue');             // ?string，空队列返回 null
$client->qeIsEmpty('task_queue');           // bool
$count = $client->qeCount('task_queue');    // int
$client->qeExpire('task_queue', 60);        // bool：整个队列 60 秒后过期
$client->qeTtl('task_queue');               // ?int：-2 不存在 / -1 无过期 / 剩余秒数
$client->ack($token);                       // bool：确认消息
$client->nack($token);                      // bool：拒绝并重新入队
$client->failed('task_queue');              // array：死信列表
$client->clearFailed('task_queue');         // bool
```

::: tip 方法名
队列的判定/计数方法是 `qeIsEmpty()` / `qeCount()`；TTL 方法为 `qeExpire()` / `qeTtl()`，避免与字符串 `expire()` / `ttl()` 冲突。
:::

消费者回调通过 `Client\Queue` 封装。它自建一条独立的异步连接，构造参数是连接选项数组：

```php
use Larmias\SharedMemory\Client\Queue;

$queue = new Queue([
    'host' => '127.0.0.1',
    'port' => 2000,
    'password' => '123456',
]);
$queue->addConsumer('task_queue', function ($data, string $token) {
    // 处理任务；正常返回后客户端自动 ack，抛异常时自动 nack
});
$queue->delConsumer('task_queue');
$queue->hasConsumer('task_queue');   // bool：命令是否发出
$queue->close();                     // 用毕关闭异步连接
```

`addConsumer()` 注册后会立即消费队列中已存在的消息，不需要等待下一次入队。消费失败超过 3 次会进入死信列表，可通过 `failed()` 查看。

## 频道操作

```php
$client->publish('news', 'Hello');                    // bool，同步版本
$client->publish(['news', 'updates'], 'New update');
$client->channelExpire('news', 60);                   // bool：频道 60 秒后过期
$client->channelTtl('news');                          // ?int：-2 不存在 / -1 无过期 / 剩余秒数
```

::: tip 方法名
频道 TTL 使用 `channelExpire()` / `channelTtl()`，避免与字符串 `expire()` / `ttl()` 冲突。
:::

订阅/频道查询的回调方式通过 `Client\Channel` 封装，同样构造连接选项数组：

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
$channel->publish('news', 'Hello');   // 异步版本，只发送不等响应
$channel->close();
```

`Client\Channel` / `Client\Queue` 的这些方法返回 `bool`（命令是否发送成功），消息通过回调异步接收。

## 底层命令

需要直接发命令时：

```php
$client->sendCommand('str:set', ['key', 'value']);  // bool：只发送
$result = $client->command('str:get', ['key']);     // ?Result：发送并读取响应
$result = $client->read();                          // ?Result：读下一条响应

if ($result && $result->success) {
    echo $result->data;
}
```

命令名为 `命令:操作` 形式，如 `str:get`、`queue:enqueue`、`channel:publish`。`Message\Result` 有公开的 `data`（mixed）与 `success`（bool）属性，以及 `toArray()` / `toString()` / `parse()`。

## 异步命令

`Client\Queue` 与 `Client\Channel` 继承 `Client\Command\AsyncCommand`（抽象基类，不能直接实例化）。构造参数为连接选项数组，内部使用异步连接，回调接收服务端推送的数据。需要自定义异步消费时继承它并实现 `onMessage(array $data)`，用毕调用 `close()`。

## 连接池

`Client::getConnection()` 返回代理连接，通过 `ClientPool` 复用连接。调用 `select()` 指定的数据库会在当前协程上下文中保持，后续操作仍使用该连接，协程结束时归还；其余调用结束即归还池。池配置见上文 `pool` 键。

## 错误处理

`Larmias\SharedMemory\Exceptions\ClientException` 表示客户端错误；网络异常来自底层 `TcpClient`。使用前可检查连接状态：

```php
if (!$client->isConnected()) {
    $client->connect();
}
```
