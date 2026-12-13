# JSON-RPC

JSON-RPC 组件基于 JSON-RPC 2.0 报文格式，通过 TCP 传输并配合帧协议解决粘包问题，提供「服务端暴露服务方法 + 客户端像调用本地方法一样远程调用」的能力。

服务端基于[运行容器](../core/engine.md)的 TCP Server 工作进程，客户端基于 [TCP 客户端](../net/client/tcp.md)的连接池。

## 安装与配置

```bash
composer require larmias/json-rpc
```

组件通过 Composer 自动注册 `JsonRpcServiceProvider`，用 `bindIf` 绑定以下接口（可提前绑定覆盖）：

| 接口 | 默认实现 |
| --- | --- |
| `ServiceCollectorInterface` | `ServiceCollector` |
| `ParserInterface` | `JsonParser` |
| `ProtocolInterface` | `FrameProtocol` |

发布配置：

```bash
php bin/larmias vendor:publish
```

配置模板 `config/jsonRpc.php`：

```php
<?php

use Larmias\JsonRpc\Protocol\FrameProtocol;

return [
    'host' => '127.0.0.1',
    'port' => 2000,
    'timeout' => 3,          // 连接超时（秒）
    'protocol' => FrameProtocol::class,
];
```

客户端读取的是 `jsonRpc` 配置键。完整可用的客户端配置项：

| 键 | 默认 | 说明 |
| --- | --- | --- |
| `host` | `127.0.0.1` | 服务端地址 |
| `port` | `2000` | 服务端端口 |
| `timeout` | `3` | 连接超时（秒） |
| `recv_timeout` | `0` | 接收响应超时（秒），建议显式设置，避免永久等待 |
| `protocol` | `FrameProtocol::class` | 帧协议，客户端构造时默认设为该类，配置可覆盖 |
| `pool` | `[]` | 底层 TCP 客户端连接池配置 |

## 服务端

### 定义服务类

服务类是普通 PHP 类，无需继承基类，公开方法即为可调用的远程方法：

```php
namespace App\Service;

class UserService
{
    public function getUserInfo(int|string $id): array
    {
        return ['id' => $id, 'username' => 'larmias'];
    }
}
```

`params` 数组按顺序作为方法参数传入，参数由调度器解析（支持容器注入）。

### 注册服务

```php
use Larmias\JsonRpc\Contracts\ServiceCollectorInterface;

/** @var ServiceCollectorInterface $collector */
$collector = $container->get(ServiceCollectorInterface::class);

// 注册服务类的所有 public 方法（跳过 __ 开头的方法）
$collector->registerService(UserService::class);
$collector->registerService([UserService::class, OrderService::class]);

// 只注册单个方法：字符串、数组或嵌套数组形式
$collector->register(UserService::class . '@getUserInfo');
$collector->register([UserService::class, 'getUserInfo']);
$collector->register([[UserService::class, 'getUserInfo']]);
```

注册后的方法标识为 `类名@方法名`（如 `App\Service\UserService@getUserInfo`），客户端调用时必须使用这个完整标识。

### 启动 TCP Server

在运行容器的 worker 启动回调中注册服务，使用 `TcpServer::onReceive` 作为接收回调：

```php
use Larmias\Contracts\ApplicationInterface;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\EngineConfig;
use Larmias\Engine\Kernel;
use Larmias\JsonRpc\Contracts\ServiceCollectorInterface;
use Larmias\JsonRpc\TcpServer;

/** @var ApplicationInterface $app */
$kernel = new Kernel($app->getContainer());
$kernel->setConfig(EngineConfig::build([
    'driver' => \Larmias\Engine\Swoole\Driver::class,
    'workers' => [[
        'name' => 'rpc',
        'type' => WorkerType::TCP_SERVER,
        'host' => '0.0.0.0',
        'port' => 2000,
        'settings' => [
            \Larmias\Engine\Constants::OPTION_PROTOCOL => \Larmias\JsonRpc\Protocol\FrameProtocol::class,
        ],
        'callbacks' => [
            Event::ON_RECEIVE => [TcpServer::class, 'onReceive'],
        ],
    ]],
    'callbacks' => [
        Event::ON_WORKER_START => function () use ($app) {
            $collector = $app->getContainer()->get(ServiceCollectorInterface::class);
            $collector->registerService(UserService::class);
        },
    ],
]));
$kernel->run();
```

::: warning
TCP worker 必须配置 `protocol` 为 `FrameProtocol`，否则无法正确拆包，会出现半个报文或粘连报文导致解析失败。
:::

注册时机建议放在 `ON_WORKER_START` 回调中：每个 worker 进程独立持有自己的 `ServiceCollector` 实例，需要在进程启动时完成注册。

## 客户端

### 调用远程方法

```php
use Larmias\JsonRpc\Client;

/** @var Client $client */
$client = $container->get(Client::class);

$user = $client->call(App\Service\UserService::class . '@getUserInfo', 1);
// ['id' => 1, 'username' => '...']
```

`call(string $method, ...$args)`：

- `$method` 为「类名@方法名」标识，其余参数按顺序作为 `params` 传给服务端方法；
- 成功时返回 `result`；
- 响应带 `error` 时抛 `JsonRpcResponseException`，消息为错误 message、code 为错误 code；
- 连接无响应（返回空）时抛 `JsonRpcResponseException('Service call failed')`；
- 每次调用都会在同一租约连接内完成请求-响应；协程运行时（Swoole 或 Workerman Fiber）池内连接自动使用异步 IO，不会阻塞 worker。

### 发送原始请求

```php
use Larmias\JsonRpc\Message\Request;

$request = new Request(
    method: App\Service\UserService::class . '@getUserInfo',
    params: [1],
    jsonrpc: '2.0',
    id: 'req-001',
);

$response = $client->callRequest($request);

if ($response->getError()) {
    echo $response->getError()->getMessage();
} else {
    var_dump($response->getResult());
}
```

## 消息对象

| 对象 | 构造参数 |
| --- | --- |
| `Request` | `string $method`、`array $params = []`、`string $jsonrpc = '2.0'`、`?string $id = null` |
| `Response` | `mixed $result = []`、`?ErrorInterface $error = null`、`string $jsonrpc = '2.0'`、`?string $id = null` |
| `Error` | `int $code`、`$message = ''`、`mixed $data = null` |

- `Request` 提供 `getMethod()` / `setMethod()`、`getParams()` / `setParams()`、`getJsonRpc()` / `setJsonRpc()`、`getId()` / `setId()`；
- `Response` 提供 `getResult()` / `setResult()`、`getError()` / `setError()`、`getJsonrpc()` / `setJsonrpc()`、`getId()` / `setId()`（注意方法名中 `rpc` 为小写）；
- `Error` 提供 `getCode()` / `setCode()`、`getMessage()` / `setMessage()`、`getData()` / `setData()`。

三个对象均实现 `JsonSerializable`。

## 自定义解析与协议

`ParserInterface` 定义四个方法，替换 `JsonParser` 可实现自定义报文编码：

```php
interface ParserInterface
{
    public function encodeResponse(ResponseInterface $response): string;
    public function decodeResponse(string $contents): ResponseInterface;
    public function encodeRequest(RequestInterface $request): string;
    public function decodeRequest(string $contents): RequestInterface;
}
```

用容器 `bind()` 覆盖默认绑定（需在服务提供者的 `bindIf` 之前，或直接覆盖）：

```php
$container->bind(ParserInterface::class, MyParser::class);
```

`ProtocolInterface` 默认实现 `FrameProtocol` 继承 `Larmias\Codec\Protocol\FrameProtocol`，以 4 字节大端序长度前缀封装报文，长度包含头部自身。客户端构造时默认使用 `FrameProtocol`，配置中的 `protocol` 可覆盖。

## 异常处理

- `JsonRpcException extends RuntimeException`；`JsonRpcResponseException extends JsonRpcException`，客户端收到错误响应或无响应时抛出。
- 服务端调度失败（如服务不存在）会生成错误响应：`Service does not exist:xxx`（code 为 `0`）；服务方法抛出的异常，其 `getCode()` / `getMessage()` 会写入响应 `error`（`data` 为 `null`），因此错误码取决于异常对象，而非标准 JSON-RPC 保留码段。
- 单个请求的解析或调度异常不会导致工作进程退出，服务端会返回错误响应。若构造错误响应本身失败，客户端可能收不到响应，此时 `recv_timeout` 会生效。
