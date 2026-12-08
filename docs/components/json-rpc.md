# JSON-RPC

JSON-RPC 组件基于 JSON-RPC 2.0 报文格式，通过 TCP 传输并配合帧协议解决粘包问题，提供「服务端暴露服务方法 + 客户端像调用本地方法一样远程调用」的能力。

服务端基于[运行容器](../core/engine.md)的 TCP Server 工作进程，客户端基于[TCP 客户端](../net/client/tcp.md)的连接池。

## 工作原理

```
客户端 Client::call()
   ↓ encodeRequest() + FrameProtocol::pack()
TCP 连接（4 字节长度前缀 + JSON 报文）
   ↓ FrameProtocol 拆包 → decodeRequest()
服务端 TcpServer::onReceive()
   ↓ ServiceCollector::dispatch() → 容器调用服务方法
   ↓ encodeResponse() + 帧封装 → 回写连接
客户端 decodeResponse() → 返回结果 / 抛异常
```

报文遵循 JSON-RPC 2.0 结构：

```json
// 请求
{"id": null, "jsonrpc": "2.0", "method": "App\\Service\\UserService@getUserInfo", "params": [1]}

// 成功响应
{"id": null, "jsonrpc": "2.0", "result": {"id": 1, "username": "..."}}

// 错误响应
{"id": null, "jsonrpc": "2.0", "error": {"code": 0, "message": "Service does not exist:...", "data": null}}
```

## 安装与配置

```bash
composer require larmias/json-rpc
```

组件通过 Composer 自动注册 `JsonRpcServiceProvider`，在容器中绑定以下接口：

| 接口 | 默认实现 |
| --- | --- |
| `ServiceCollectorInterface` | `ServiceCollector` |
| `ParserInterface` | `JsonParser` |
| `ProtocolInterface` | `FrameProtocol` |

发布配置文件：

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

客户端读取的是 `jsonRpc` 配置键（不是文件名推导的 `jsonRpc` 以外的名字）。完整可用的客户端配置还包括：

| 键 | 默认 | 说明 |
| --- | --- | --- |
| `host` | `127.0.0.1` | 服务端地址 |
| `port` | `2000` | 服务端端口 |
| `timeout` | `3` | 连接超时（秒） |
| `recv_timeout` | `0` | 接收响应超时（秒），建议显式设置，避免永久等待 |
| `protocol` | `FrameProtocol::class` | 帧协议，客户端构造时强制设为该类，配置可覆盖 |
| `pool` | `[]` | 底层 TCP 客户端连接池配置 |

## 服务端

### 定义服务类

服务类是普通 PHP 类，无需继承基类；公开方法即为可调用的远程方法。

```php
namespace App\Service;

class UserService
{
    public function getUserInfo(int|string $id): array
    {
        return [
            'id' => $id,
            'username' => 'larmias',
        ];
    }
}
```

方法参数由容器通过 dispatcher 注入/解析：`params` 数组按顺序作为方法参数传入。

### 注册服务

通过 `ServiceCollectorInterface` 在服务启动时注册：

```php
use Larmias\JsonRpc\Contracts\ServiceCollectorInterface;

/** @var ServiceCollectorInterface $collector */
$collector = $container->get(ServiceCollectorInterface::class);

// 注册服务类的所有 public 方法（跳过 __ 开头的方法）
$collector->registerService(UserService::class);
$collector->registerService([UserService::class, OrderService::class]);

// 只注册单个方法：字符串 "类名@方法名"
$collector->register(UserService::class . '@getUserInfo');

// 只注册单个方法：数组形式
$collector->register([UserService::class, 'getUserInfo']);
$collector->register([[UserService::class, 'getUserInfo']]);
```

注册后的方法标识为 `类名@方法名`（例如 `App\Service\UserService@getUserInfo`），客户端调用时必须使用这个完整标识。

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
TCP worker 必须配置 `protocol` 为 `FrameProtocol`（Workerman 驱动也可用框架提供的帧协议），否则无法正确拆包，会出现半个报文或粘连报文导致解析失败。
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

- `$method` 为「类名@方法名」标识；
- 剩余参数按顺序作为 `params` 传给服务端方法；
- 成功时返回 `result`；
- 响应中带 `error` 时抛出 `JsonRpcResponseException`，异常消息为错误 message、code 为错误 code；
- 连接无响应（返回空）时抛出 `JsonRpcResponseException('Service call failed')`。

### 发送原始请求

需要自定义请求对象时，用 `callRequest()` 拿到完整响应：

```php
use Larmias\JsonRpc\Message\Request;
use Larmias\JsonRpc\Client;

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

### Request

`Larmias\JsonRpc\Message\Request` 构造参数：

| 参数 | 类型 | 默认 | 说明 |
| --- | --- | --- | --- |
| `method` | `string` | 必填 | 方法标识 `类名@方法名` |
| `params` | `array` | `[]` | 方法参数列表 |
| `jsonrpc` | `string` | `2.0` | 协议版本 |
| `id` | `?string` | `null` | 请求 ID |

提供 `getMethod()` / `setMethod()`、`getParams()` / `setParams()`、`getJsonRpc()` / `setJsonRpc()`、`getId()` / `setId()`。

### Response

`Larmias\JsonRpc\Message\Response` 构造参数：`result`（默认 `[]`）、`error`（`?ErrorInterface`）、`jsonrpc`（`2.0`）、`id`（`?string`）。提供对应的 getter/setter。

### Error

`Larmias\JsonRpc\Message\Error` 构造参数：`code`、`message`、`data`，提供 `getCode()` / `getMessage()` / `getData()` 及对应 setter。

## 自定义解析与协议

`ParserInterface` 定义四个方法，可替换 `JsonParser` 实现自定义报文编码：

```php
interface ParserInterface
{
    public function encodeResponse(ResponseInterface $response): string;
    public function decodeResponse(string $contents): ResponseInterface;
    public function encodeRequest(RequestInterface $request): string;
    public function decodeRequest(string $contents): RequestInterface;
}
```

替换时通过服务提供者的 `bindIf` 之前先绑定，或用容器 `bind()` 覆盖默认绑定：

```php
$container->bind(ParserInterface::class, MyParser::class);
```

`ProtocolInterface` 默认实现 `FrameProtocol` 继承 `Larmias\Codec\Protocol\FrameProtocol`：以 4 字节大端序（`N`）长度前缀封装报文，长度包含头部自身。客户端构造时强制使用 `FrameProtocol`，配置中的 `protocol` 可覆盖。

## 报文编解码细节

默认解析器 `JsonParser`（`VERSION = '2.0'`）：

- `encodeRequest()` 固定输出 `id`、`jsonrpc`、`method`、`params` 四个键；`Request` 默认 `id` 为 `null`。
- `encodeResponse()` 用**常量 `VERSION`（`'2.0'`）**写 `jsonrpc`，而非取响应自身的 `jsonrpc`；有 `error` 时输出 `error`，否则输出 `result`。
- `decodeRequest()` 直接读取 `data['method']`、`data['params']`、`data['jsonrpc']`，`id` 缺省为 `null`——报文缺少 `method`/`params`/`jsonrpc` 键会报错，因此报文必须由本组件或遵循相同结构的客户端产生。
- `decodeResponse()` 有 `error` 时构造 `Error(code, message, data)`（各键缺省为 `0` / `''` / `null`），否则写入 `result`。

报文的 JSON 编解码走 [编解码组件](./codec.md) 的 `Json`（强制 `JSON_THROW_ON_ERROR`）。

## 异常处理

- `JsonRpcException extends RuntimeException`：服务端调度失败（如服务不存在）时创建；`JsonRpcResponseException extends JsonRpcException`：客户端收到错误响应或无响应时抛出。
- `ServiceCollector::dispatch()` 捕获任何 `Throwable`，把异常的 `getCode()` / `getMessage()` 写入响应 `error`（`data` 为 `null`），因此错误码取决于服务端抛出的异常对象，而非标准 JSON-RPC 保留码段。
- `TcpServer::onReceive()` 在更外层也做异常兜底：解析或调度抛错时构造错误响应并在 `finally` 中回写，单个请求异常不会导致工作进程退出。若构造错误响应本身再次失败，只打印异常日志、不回写（客户端可能收不到响应，此时 `recv_timeout` 就有了用武之地）。
