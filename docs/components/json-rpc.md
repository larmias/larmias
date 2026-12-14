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

配置模板 `config/jsonRpc.php`（Provider 的 `boot()` 已登记发布路径）：

```php
<?php

use Larmias\JsonRpc\Protocol\FrameProtocol;

return [
    'host' => '127.0.0.1',
    'port' => 2000,
    'timeout' => 3,                 // 连接/发送超时（秒）
    'recv_timeout' => 3,            // 接收响应超时（秒）
    'max_package_size' => 2 * 1024 * 1024, // 单帧上限，防止异常长度耗尽内存
    'protocol' => FrameProtocol::class,
];
```

客户端读取的是 `jsonRpc` 配置键。完整可用的客户端配置项：

| 键 | 默认 | 说明 |
| --- | --- | --- |
| `host` | `127.0.0.1` | 服务端地址 |
| `port` | `2000` | 服务端端口 |
| `timeout` | `3` | 连接/发送超时（秒） |
| `recv_timeout` | `3` | 接收响应超时（秒） |
| `max_package_size` | `2097152` | 单帧最大字节数 |
| `protocol` | `ProtocolInterface` 绑定实现 | 默认取容器中 `ProtocolInterface` 绑定类的类名，未绑定时回退 `FrameProtocol` |
| `pool` | `[]` | 底层 TCP 客户端连接池配置 |

> 本组件依赖框架的服务提供者与容器能力，请在 `larmias` 框架应用内使用。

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

`params` 数组按顺序作为方法参数传入，参数由调度器解析（支持容器注入）。也支持 JSON-RPC 命名参数（`params` 为对象），调度器会按参数名（含下划线命名）绑定；缺失必填参数返回 `-32602`。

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

::: tip
- 未携带 `id` 的请求视为 notification，服务端会执行方法但不回包；
- 当前不支持 batch（顶层 JSON 数组）请求：非空数组返回数组形态的 `[{"jsonrpc":"2.0","id":null,"error":{"code":-32600,...}}]`，空数组返回单个 `-32600` 错误对象。
:::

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
- 连接失败、无响应或超时抛 `JsonRpcResponseException('Service call failed')`；
- 每次调用都会在同一租约连接内完成请求-响应，并按请求 `id` 过滤迟到响应，避免复用连接时把上一次的响应错配给本次调用；
- 协程运行时（Swoole 或 Workerman Fiber）池内连接自动使用异步 IO，不会阻塞 worker。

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

`callRequest()` 会在 `id` 为 `null` 时自动生成一个自增整数 id 用于响应匹配（不会修改传入对象），因此返回的 `Response` 中 `id` 为自动生成的值；需要固定 id 时在构造 `Request` 时显式设置。

## 消息对象

| 对象 | 构造参数 |
| --- | --- |
| `Request` | `string $method`、`array $params = []`、`string $jsonrpc = '2.0'`、`int\|string\|null $id = null` |
| `Response` | `mixed $result = null`、`?ErrorInterface $error = null`、`string $jsonrpc = '2.0'`、`int\|string\|null $id = null` |
| `Error` | `int $code`、`string $message = ''`、`mixed $data = null` |

- `Request` 提供 `getMethod()` / `setMethod()`、`getParams()` / `setParams()`、`getJsonRpc()` / `setJsonRpc()`、`getId()` / `setId()`、`isNotification()`（未携带 `id` 时为 true）；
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

`ProtocolInterface` 默认实现 `FrameProtocol` 继承 `Larmias\Codec\Protocol\FrameProtocol`，以 4 字节大端序长度前缀封装报文，长度包含头部自身。客户端构造时从容器解析 `ProtocolInterface` 绑定取默认协议类，未绑定时回退 `FrameProtocol`；配置中的 `protocol` 优先级最高。`FrameProtocol` 会拒绝小于 4 字节的非法帧长，并配合 `max_package_size` 限制单帧大小。

## 异常处理

- `JsonRpcException extends RuntimeException`；`JsonRpcResponseException extends JsonRpcException`，客户端收到错误响应、无响应或超时时抛出。
- 保留错误码定义在 `Larmias\JsonRpc\ErrorCode`：`-32700` 解析错误、`-32600` 无效请求、`-32601` 方法不存在、`-32602` 无效参数、`-32603` 内部错误。
- 服务端调度失败会生成错误响应：方法不存在为 `-32601`，参数缺失（容器绑定失败）为 `-32602`；服务方法抛出的异常保留其 `getCode()`（非 int code 会转换为 int）与 `getMessage()`，`data` 为 `null`。
- 单个请求的解析或调度异常不会导致工作进程退出：解析错误返回 `-32700`，未知异常返回 `-32603`；batch 请求返回 `-32600`；notification（无 `id`）不回包。
- 响应编码失败（如结果包含 resource 或非法 UTF-8）时，服务端会降级为 `-32603 Internal error` 响应，避免客户端只能等待 `recv_timeout`。
