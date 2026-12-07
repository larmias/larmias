# Guzzle 客户端

Guzzle 客户端组件提供了对 Guzzle HTTP 客户端的协程支持，使其能够在 Swoole 协程环境中正常工作。

## 主要特性

- 协程环境支持
- 自动切换协程处理器
- 完整的 Guzzle 功能
- 兼容 Guzzle 请求选项
- SSL 证书验证
- 代理支持

## 安装与配置

### 安装

```bash
composer require larmias/guzzle
```

## 基本使用

### 创建客户端

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);

// 创建客户端
$client = $clientFactory->create([
    'base_uri' => 'https://api.example.com',
    'timeout' => 5.0,
]);
```

### 发送 GET 请求

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);
$client = $clientFactory->create();

// 发送 GET 请求
$response = $client->get('https://api.example.com/users');

// 获取响应内容
$body = $response->getBody()->getContents();

// 获取状态码
$statusCode = $response->getStatusCode();

// 获取响应头
$headers = $response->getHeaders();
```

### 发送 POST 请求

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);
$client = $clientFactory->create();

// 发送 POST 请求
$response = $client->post('https://api.example.com/users', [
    'json' => [
        'name' => 'John Doe',
        'email' => 'john@example.com',
    ],
]);

// 获取响应内容
$body = $response->getBody()->getContents();
```

### 发送 PUT 请求

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);
$client = $clientFactory->create();

// 发送 PUT 请求
$response = $client->put('https://api.example.com/users/1', [
    'json' => [
        'name' => 'Jane Doe',
        'email' => 'jane@example.com',
    ],
]);
```

### 发送 DELETE 请求

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);
$client = $clientFactory->create();

// 发送 DELETE 请求
$response = $client->delete('https://api.example.com/users/1');
```

## 协程支持

### 协程环境自动检测

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);

// 在协程环境中自动使用协程处理器
go(function () use ($clientFactory) {
    $client = $clientFactory->create();
    
    $response = $client->get('https://api.example.com/users');
    echo $response->getBody()->getContents();
});
```

### 非协程环境

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);

// 在非协程环境中使用默认处理器
$client = $clientFactory->create();

$response = $client->get('https://api.example.com/users');
echo $response->getBody()->getContents();
```

## 请求选项

### 基础选项

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);
$client = $clientFactory->create();

// 设置基础选项
$response = $client->get('https://api.example.com/users', [
    'timeout' => 5.0,           // 超时时间（秒）
    'connect_timeout' => 3.0,    // 连接超时时间（秒）
    'delay' => 1000,            // 延迟（毫秒）
]);
```

### 请求头

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);
$client = $clientFactory->create();

// 设置请求头
$response = $client->get('https://api.example.com/users', [
    'headers' => [
        'Authorization' => 'Bearer token',
        'Accept' => 'application/json',
        'User-Agent' => 'MyApp/1.0',
    ],
]);
```

### 查询参数

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);
$client = $clientFactory->create();

// 设置查询参数
$response = $client->get('https://api.example.com/users', [
    'query' => [
        'page' => 1,
        'limit' => 10,
        'status' => 'active',
    ],
]);
```

### 请求体

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);
$client = $clientFactory->create();

// JSON 请求体
$response = $client->post('https://api.example.com/users', [
    'json' => [
        'name' => 'John Doe',
        'email' => 'john@example.com',
    ],
]);

// 表单数据
$response = $client->post('https://api.example.com/users', [
    'form_params' => [
        'name' => 'John Doe',
        'email' => 'john@example.com',
    ],
]);

// 原始数据
$response = $client->post('https://api.example.com/users', [
    'body' => json_encode([
        'name' => 'John Doe',
        'email' => 'john@example.com',
    ]),
]);
```

### 文件上传

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);
$client = $clientFactory->create();

// 上传文件
$response = $client->post('https://api.example.com/upload', [
    'multipart' => [
        [
            'name' => 'file',
            'contents' => fopen('/path/to/file.txt', 'r'),
            'filename' => 'file.txt',
        ],
        [
            'name' => 'description',
            'contents' => 'File description',
        ],
    ],
]);
```

### SSL 证书验证

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);
$client = $clientFactory->create();

// 启用 SSL 验证
$response = $client->get('https://api.example.com/users', [
    'verify' => true,
]);

// 禁用 SSL 验证
$response = $client->get('https://api.example.com/users', [
    'verify' => false,
]);

// 指定 CA 证书
$response = $client->get('https://api.example.com/users', [
    'verify' => '/path/to/cacert.pem',
]);
```

### 代理设置

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);
$client = $clientFactory->create();

// 设置代理
$response = $client->get('https://api.example.com/users', [
    'proxy' => 'http://proxy.example.com:8080',
]);

// 设置不同协议的代理
$response = $client->get('https://api.example.com/users', [
    'proxy' => [
        'http' => 'http://proxy.example.com:8080',
        'https' => 'https://proxy.example.com:8443',
        'no' => ['localhost', 'example.com'],
    ],
]);
```

### 超时设置

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);
$client = $clientFactory->create();

// 设置超时
$response = $client->get('https://api.example.com/users', [
    'timeout' => 5.0,           // 总超时时间
    'connect_timeout' => 3.0,    // 连接超时时间
]);
```

### Swoole 选项

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);
$client = $clientFactory->create();

// 设置 Swoole 选项
$response = $client->get('https://api.example.com/users', [
    'swoole' => [
        'timeout' => 5.0,
        'keep_alive' => true,
        'socket_buffer_size' => 1024 * 1024 * 2,
    ],
]);
```

## 响应处理

### 获取响应内容

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);
$client = $clientFactory->create();

$response = $client->get('https://api.example.com/users');

// 获取响应内容（字符串）
$body = $response->getBody()->getContents();

// 获取响应内容（流）
$stream = $response->getBody();

// 逐行读取
while (!$stream->eof()) {
    echo $stream->read(1024);
}

// 获取响应大小
$size = $response->getBody()->getSize();
```

### 获取状态码

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);
$client = $clientFactory->create();

$response = $client->get('https://api.example.com/users');

// 获取状态码
$statusCode = $response->getStatusCode();

// 检查状态码
if ($response->getStatusCode() === 200) {
    // 请求成功
}

// 获取原因短语
$reasonPhrase = $response->getReasonPhrase();
```

### 获取响应头

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);
$client = $clientFactory->create();

$response = $client->get('https://api.example.com/users');

// 获取所有响应头
$headers = $response->getHeaders();

// 获取指定响应头
$contentType = $response->getHeader('Content-Type');

// 获取指定响应头（字符串）
$contentType = $response->getHeaderLine('Content-Type');

// 检查响应头是否存在
if ($response->hasHeader('Content-Type')) {
    // 响应头存在
}
```

### 解析 JSON 响应

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);
$client = $clientFactory->create();

$response = $client->get('https://api.example.com/users');

// 解析 JSON 响应
$data = json_decode($response->getBody()->getContents(), true);

// 获取数组
$users = $data['data'];

// 获取对象
$user = $data['data'][0];
```

### 保存响应到文件

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);
$client = $clientFactory->create();

// 保存响应到文件
$response = $client->get('https://api.example.com/image.png', [
    'sink' => '/path/to/image.png',
]);

// 保存响应到资源
$fp = fopen('/path/to/image.png', 'w');
$response = $client->get('https://api.example.com/image.png', [
    'sink' => $fp,
]);
fclose($fp);
```

## 高级用法

### 请求日志

```php
use Larmias\Guzzle\ClientFactory;
use GuzzleHttp\Middleware;
use GuzzleHttp\MessageFormatter;

$clientFactory = $container->get(ClientFactory::class);
$client = $clientFactory->create();

// 添加日志中间件
$loggerMiddleware = Middleware::log(
    logger(),
    new MessageFormatter('{method} {uri} - {code} - {req_body} - {res_body}')
);

$handlerStack = $client->getConfig('handler');
$handlerStack->push($loggerMiddleware);

// 发送请求
$response = $client->get('https://api.example.com/users');
```

### 请求统计

```php
use Larmias\Guzzle\ClientFactory;

$clientFactory = $container->get(ClientFactory::class);
$client = $clientFactory->create();

// 添加请求统计
$response = $client->get('https://api.example.com/users', [
    'on_stats' => function (GuzzleHttp\TransferStats $stats) {
        echo "请求时间: " . $stats->getTransferTime() . " 秒\n";
        echo "上传大小: " . $stats->getHandlerStats()['upload_size'] . " 字节\n";
        echo "下载大小: " . $stats->getHandlerStats()['download_size'] . " 字节\n";
    },
]);
```