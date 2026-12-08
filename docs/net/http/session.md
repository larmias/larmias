# Session 会话管理

`larmias/session` 提供会话管理，支持文件与 Redis 两种存储驱动。会话数据通过 `SessionInterface` 操作，由 `SessionMiddleware` 负责在请求生命周期中启动、读写 Cookie 与保存。

## 基本使用

框架环境下从容器获取 `SessionInterface`（默认绑定见服务提供者），以下假设变量 `$session` 已注入：

```php
use Larmias\Contracts\SessionInterface;

// 设置 Session 数据（支持点号路径）
$session->set('user_id', 123);
$session->set('cart.items', ['item1', 'item2']);

// 获取（支持点号路径与默认值）
$userId = $session->get('user_id');
$cartItems = $session->get('cart.items', []);

// 全部数据
$allData = $session->all();
```

### 检查与删除

```php
$session->has('user_id');          // 是否存在
$userId = $session->pull('user_id'); // 取值并删除
$session->delete('user_name');      // 删除
$session->clear();                  // 清空
$session->destroy();                // 销毁当前会话

// 向数组型数据追加
$session->push('cart.items', 'item3');
$session->push('notifications', ['type' => 'info', 'message' => 'Welcome']);
```

### 生命周期

```php
$session->start();          // 启动会话，返回 bool
$session->save();           // 保存会话数据，返回 bool
$session->isStarted();      // 是否已启动
$session->setData([...]);   // 整体替换会话数据
```

::: tip
业务代码通常不需要手动调用 `start()` / `save()`——`SessionMiddleware` 会在 `process()` 中自动 `start()`，并在请求处理结束后于 `finally` 块中 `save()`（即使处理器抛异常也会保存）。
:::

### Session ID 与名称

```php
$session->getId();                  // 获取 ID
$session->setId('custom_id');       // 设置 ID
$session->getName();                // 获取名称（如 PHPSESSID）
$session->setName('MY_SESSION');    // 设置名称
$session->validId($sessionId);      // 校验 ID 格式
$session->generateSessionId();      // 生成新 ID
$session->regenerate();             // 重新生成 ID
$session->regenerate(true);         // 重新生成并销毁旧会话
```

### 方法速查

| 方法 | 说明 |
|---|---|
| `set(string, mixed): bool` / `get(string, mixed): mixed` | 读写（支持点号） |
| `has` / `pull` / `delete` / `clear` / `destroy` | 判定与删除 |
| `push(string, mixed): bool` | 追加到数组值 |
| `all(): array` / `setData(array): void` | 整体读写 |
| `start(): bool` / `save(): bool` / `isStarted(): bool` | 生命周期 |
| `getId()` / `setId()` / `getName()` / `setName()` | ID 与名称 |
| `validId(?string)` / `generateSessionId()` / `regenerate(bool)` | ID 管理 |
| `getHandler(?string)` / `setHandler(SessionHandlerInterface)` | 存储驱动 |
| `getConfig(?string, mixed)` | 读取会话配置 |

`Session` 还实现了 `__call()`，未定义的方法调用会转发给当前存储驱动。

## Session 中间件

`SessionMiddleware` 负责从请求中读取会话 ID、启动会话、在响应中写入 Cookie，并在结束时保存：

```php
use Larmias\Session\Middleware\SessionMiddleware;

// 构造函数：(SessionInterface $session, ConfigInterface $config)
$middleware = new SessionMiddleware($session, $config);
```

其 `process()` 流程：

1. 从 Cookie 或查询参数中读取以会话名称（如 `PHPSESSID`）为键的 ID；
2. ID 非空且 `validId()` 通过则采用，否则 `generateSessionId()` 生成新 ID；
3. `session->start()` 启动会话；
4. 调用 `$handler->handle($request)`，并把会话 Cookie 写回响应；
5. 在 `finally` 中 `session->save()`。

Cookie 的过期时间取 `session.cookie_lifetime`（>0 时为 `time() + lifetime`，否则为 0 即会话 Cookie），`domain` 取 `session.domain`（未配置则用请求的 host），`secure` 依请求 scheme 是否为 https。若响应对象有 `withCookie()` 则调用它，否则退回 `Set-Cookie` 头。

::: warning
`SessionMiddleware` 需要 `config('session.domain')` 这类配置键。发布的配置模板里默认**没有** `domain` 键，取不到时为 `null`，会回退到请求 host——如需固定域名请自行在 `config/session.php` 增加 `domain`。
:::

## 会话配置

发布模板 `src/session/publish/session.php`（应用中对应 `config/session.php`）的真实内容如下：

```php
use function Larmias\Support\env;

return [
    'default' => env('SESSION_HANDLER', 'file'),   // 默认驱动
    'name' => 'PHPSESSID',                         // 会话/Cookie 名称
    'cookie_lifetime' => 0,                        // 秒，0 表示会话 Cookie
    'packer' => \Larmias\Codec\Packer\PhpSerializerPacker::class,

    'handlers' => [
        'file' => [
            'handler' => \Larmias\Session\Handler\FileHandler::class,
            'path' => null,                        // null 时用运行时临时目录
            'prefix' => 'larmias_',                // 文件名前缀
            'expire' => 86400,                     // 秒
            'data_compress' => false,
            'gc_probability' => 1,
            'gc_divisor' => 100,
        ],
        'redis' => [
            'handler' => \Larmias\Session\Handler\RedisHandler::class,
            'prefix' => 'larmias_',
            'expire' => 86400,
        ],
    ],
];
```

注意几点：

- `packer` 用的是 `Larmias\Codec\Packer\PhpSerializerPacker`（**不是** `Larmias\Codec\Json`），负责把会话数据序列化为存储字符串；
- 默认名称是 `PHPSESSID`，前缀是 `larmias_`，过期时间是 `86400`；
- `default` 可由环境变量 `SESSION_HANDLER` 覆盖；
- 模板里没有 `domain` 键，如需可自行添加。

## 存储驱动

驱动都继承 `Larmias\Session\Handler\Driver`，构造函数签名为 `__construct(ContainerInterface $container, array $config = [])`：

```php
use Larmias\Session\Handler\FileHandler;
use Larmias\Session\Handler\RedisHandler;

// 文件驱动
$session->setHandler(new FileHandler($container, [
    'path' => '/path/to/session/files',
    'prefix' => 'larmias_',
    'expire' => 86400,
    'data_compress' => false,
    'gc_probability' => 1,
    'gc_divisor' => 100,
]));

// Redis 驱动（需要 redis 组件提供 RedisFactoryInterface）
$session->setHandler(new RedisHandler($container, [
    'prefix' => 'larmias_',
    'expire' => 86400,
]));
```

驱动需实现 PHP 的 `SessionHandlerInterface`（`open` / `close` / `read` / `write` / `destroy` / `gc`）。自定义驱动继承 `Driver` 并实现这些方法，然后传给 `setHandler()` 即可。

## 协程安全

`Larmias\Session\SessionProxy` 提供基于上下文的代理：它把会话方法调用转发到当前协程上下文中解析出的 `SessionInterface` 实例，避免在协程环境下共享同一会话对象。容器默认绑定的是代理还是具体 `Session`，取决于应用的服务提供者配置。
