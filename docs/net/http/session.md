# Session 会话管理

Larmias 提供了完整的 Session 会话管理功能，支持多种存储驱动，包括文件存储和 Redis 存储。

## 基本使用

### 设置和获取 Session 数据

```php
// 设置 Session 数据
$session->set('user_id', 123);
$session->set('user_name', 'John Doe');
$session->set('cart.items', ['item1', 'item2']);

// 获取 Session 数据
$userId = $session->get('user_id');
$userName = $session->get('user_name');
$cartItems = $session->get('cart.items', []); // 带默认值

// 获取所有 Session 数据
$allData = $session->all();
```

### 检查和删除 Session 数据

```php
// 检查 Session 数据是否存在
if ($session->has('user_id')) {
    // 数据存在
}

// 获取并删除 Session 数据
$userId = $session->pull('user_id');

// 删除 Session 数据
$session->delete('user_name');

// 清空所有 Session 数据
$session->clear();
```

### 数组操作

```php
// 向 Session 数组添加数据
$session->push('cart.items', 'item3');
$session->push('notifications', ['type' => 'info', 'message' => 'Welcome']);
```

### Session ID 管理

```php
// 获取 Session ID
$sessionId = $session->getId();

// 设置 Session ID
$session->setId('custom_session_id');

// 验证 Session ID 是否有效
if ($session->validId($sessionId)) {
    // ID 有效
}

// 重新生成 Session ID
$session->regenerate();

// 重新生成 Session ID 并删除旧 Session
$session->regenerate(true);
```

### Session 名称

```php
// 获取 Session 名称
$sessionName = $session->getName();

// 设置 Session 名称
$session->setName('MY_SESSION');
```

### 销毁 Session

```php
// 销毁 Session
$session->destroy();
```

## Session 中间件

### 使用 Session 中间件

```php
use Larmias\Session\Middleware\SessionMiddleware;

// 在路由中使用
$app->addMiddleware(new SessionMiddleware($session, $config));

// 在特定路由中使用
$app->get('/profile', function ($request, $response) {
    // 可以直接使用 Session
    $userId = $this->session->get('user_id');
    return $response->json(['user_id' => $userId]);
})->add(new SessionMiddleware($session, $config));
```

### Session 中间件配置

```php
// 配置 Session 中间件
$config = [
    'session' => [
        'name' => 'MY_SESSION',
        'cookie_lifetime' => 7200, // 2 小时
        'domain' => '.example.com',
        'default' => 'file', // 默认驱动
        'handlers' => [
            'file' => [
                'handler' => \Larmias\Session\Handler\FileHandler::class,
                'path' => '/path/to/session/files',
                'expire' => 1440, // 24 分钟
                'prefix' => 'sess',
                'data_compress' => false,
                'gc_probability' => 1,
                'gc_divisor' => 100,
            ],
            'redis' => [
                'handler' => \Larmias\Session\Handler\RedisHandler::class,
                'prefix' => 'sess:',
                'expire' => 7200, // 2 小时
            ],
        ],
    ],
];
```

## Session 存储驱动

### 文件存储驱动

```php
// 使用文件存储驱动
$session->setHandler(new FileHandler($container, [
    'path' => '/path/to/session/files',
    'expire' => 1440, // 24 分钟
    'prefix' => 'sess',
    'data_compress' => false, // 是否压缩数据
    'gc_probability' => 1, // 垃圾回收概率
    'gc_divisor' => 100, // 垃圾回收分母
]));
```

### Redis 存储驱动

```php
// 使用 Redis 存储驱动
$session->setHandler(new RedisHandler($container, [
    'prefix' => 'sess:', // 键前缀
    'expire' => 7200, // 2 小时
]));
```

### 自定义存储驱动

```php
use Larmias\Session\Handler\Driver;

class CustomHandler extends Driver
{
    protected array $config = [
        'option1' => 'value1',
        'option2' => 'value2',
    ];

    public function initialize(): void
    {
        // 初始化逻辑
    }

    public function close(): bool
    {
        // 关闭连接
        return true;
    }

    public function destroy(string $id): bool
    {
        // 删除 Session
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        // 垃圾回收
        return 0;
    }

    public function open(string $path, string $name): bool
    {
        // 打开 Session
        return true;
    }

    public function read(string $id): string
    {
        // 读取 Session 数据
        return '';
    }

    public function write(string $id, string $data): bool
    {
        // 写入 Session 数据
        return true;
    }
}

// 使用自定义驱动
$session->setHandler(new CustomHandler($container, $config));
```

## Session 配置

### 配置文件示例

```php
// config/session.php

return [
    // Session 名称
    'name' => 'LARMIAS_SESSION',

    // Cookie 生命周期（秒），0 表示浏览器关闭时失效
    'cookie_lifetime' => 7200,

    // Cookie 域名
    'domain' => null,

    // 默认存储驱动
    'default' => 'file',

    // 数据打包器
    'packer' => \Larmias\Codec\Json::class,

    // 存储驱动配置
    'handlers' => [
        'file' => [
            'handler' => \Larmias\Session\Handler\FileHandler::class,
            'path' => runtime_path('sessions'),
            'expire' => 1440,
            'prefix' => '',
            'data_compress' => false,
            'gc_probability' => 1,
            'gc_divisor' => 100,
        ],
        'redis' => [
            'handler' => \Larmias\Session\Handler\RedisHandler::class,
            'prefix' => 'session:',
            'expire' => 7200,
        ],
    ],
];
```
