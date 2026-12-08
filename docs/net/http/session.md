# Session 会话管理

`larmias/session` 提供会话管理，支持文件与 Redis 两种存储驱动。业务代码通过容器注入的 `Larmias\Contracts\SessionInterface` 操作会话；在框架中该接口默认绑定到基于上下文的代理，同一协程内共享同一会话实例。

## 安装与注册

```bash
composer require larmias/session
```

`SessionServiceProvider` 在 `register()` 中把 `SessionInterface` 绑定到 `SessionProxy`（仅当未绑定时），并在 `boot()` 中发布 `config/session.php` 配置模板。

## 基本使用

从容器注入 `SessionInterface` 后即可读写会话数据，键名支持点号路径：

```php
use Larmias\Contracts\SessionInterface;

// 写
$session->set('user_id', 123);
$session->set('cart.items', ['item1', 'item2']);

// 读（支持默认值）
$userId = $session->get('user_id');
$cartItems = $session->get('cart.items', []);

// 全部
$allData = $session->all();
```

### 检查、删除与追加

```php
$session->has('user_id');             // 是否存在
$userId = $session->pull('user_id');  // 取值并删除
$session->delete('user_name');        // 删除
$session->clear();                    // 清空全部数据
$session->destroy();                  // 清空数据并销毁当前会话（同时更换 ID）

// 向数组型数据追加：若原值不是数组，会被替换为数组
$session->push('cart.items', 'item3');
$session->push('notifications', ['type' => 'info', 'message' => 'Welcome']);
```

### 生命周期

```php
$session->isStarted();     // 是否已启动
$session->setData([...]);  // 整体替换会话数据
$session->start();         // 启动会话，读取存储数据，返回 bool
$session->save();          // 保存会话数据，返回 bool
```

框架中通常无需手动调用 `start()` / `save()`，由 `SessionMiddleware` 自动完成。`save()` 在会话数据为空时会销毁该会话。

### Session ID 与名称

```php
$session->getId();                  // 获取 ID
$session->setId('custom_id');       // 设置 ID
$session->getName();                // 获取名称（默认 PHPSESSID）
$session->setName('MY_SESSION');    // 设置名称
$session->validId($sessionId);      // 校验 ID：须为 32 位字母数字
$session->generateSessionId();      // 生成新 ID（32 位）
$session->regenerate();             // 更换 ID
$session->regenerate(true);         // 更换 ID 并销毁旧会话数据
```

## Session 中间件

`Larmias\Session\Middleware\SessionMiddleware` 自动完成会话的启动、Cookie 写入与保存。把它加入全局中间件即可启用：

```php
// config/middleware.php
return [
    'http' => [
        \Larmias\Session\Middleware\SessionMiddleware::class => 0,
    ],
];
```

中间件的行为：

- 会话 ID 从请求 Cookie 读取，Cookie 中没有时回退到同名查询参数；ID 非空且通过校验（32 位字母数字）时采用，否则生成新 ID；
- 启动会话、处理请求，并在请求结束后保存会话（处理器抛异常时也会保存）；
- 响应中写入会话 Cookie：名称为会话名称，值为会话 ID；过期时间取 `session.cookie_lifetime`（大于 0 时为 `time() + lifetime`，否则为 0 即会话 Cookie），`path` 为 `/`，`domain` 取 `session.domain`（未配置则用请求 host），`secure` 依据请求 scheme 是否为 https。

::: warning
`session.domain` 默认未出现在配置模板中，取不到时会回退到请求 host。需要固定域名请在 `config/session.php` 中增加 `domain`。
:::

## 会话配置

发布后的 `config/session.php`：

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
            'path' => null,                        // null 时用系统临时目录
            'prefix' => 'larmias_',                // 存储前缀
            'expire' => 86400,                     // 秒
            'data_compress' => false,              // 是否压缩
            'gc_probability' => 1,                 // GC 概率分子
            'gc_divisor' => 100,                   // GC 概率分母
        ],
        'redis' => [
            'handler' => \Larmias\Session\Handler\RedisHandler::class,
            'prefix' => 'larmias_',
            'expire' => 86400,
        ],
    ],
];
```

- `default` 可由环境变量 `SESSION_HANDLER` 覆盖，默认 `file`；
- `packer` 默认为 `PhpSerializerPacker`，负责会话数据的序列化；
- 若 `default` 指向未配置的驱动，构造会话时抛 `InvalidArgumentException: Session handler [xxx] is not configured.`；
- 模板中没有 `domain` 键，如需固定域名请自行添加。

## 存储驱动

内置 `FileHandler` 与 `RedisHandler`，均继承 `Larmias\Session\Handler\Driver` 并实现 PHP 的 `SessionHandlerInterface`。可通过 `setHandler()` 更换驱动，或用 `getHandler()` 取回当前驱动：

```php
use Larmias\Session\Handler\FileHandler;
use Larmias\Session\Handler\RedisHandler;

$session->setHandler(new FileHandler($container, [
    'path' => '/path/to/session/files',
    'prefix' => 'larmias_',
    'expire' => 86400,
    'data_compress' => false,
    'gc_probability' => 1,
    'gc_divisor' => 100,
]));

$session->setHandler(new RedisHandler($container, [
    'prefix' => 'larmias_',
    'expire' => 86400,
]));
```

驱动配置项：

| 驱动 | 配置项 | 说明 |
| --- | --- | --- |
| File | `path` | 存储目录，`null` 时用系统临时目录 |
| File | `prefix` | 文件名前缀，同时作为子目录名 |
| File | `expire` | 过期秒数，默认 1440 |
| File | `data_compress` | 是否用 gzip 压缩数据 |
| File | `gc_probability` / `gc_divisor` | 垃圾回收触发概率，默认 1/100 |
| Redis | `prefix` | 键名前缀 |
| Redis | `expire` | 过期秒数，0 表示不设过期时间 |

Redis 驱动需要容器提供 `Larmias\Contracts\Redis\RedisFactoryInterface`。自定义驱动继承 `Driver` 并实现 `SessionHandlerInterface` 的 `open` / `close` / `read` / `write` / `destroy` / `gc` 即可。

## 方法速查

| 方法 | 说明 |
| --- | --- |
| `set` / `get` / `has` / `pull` / `delete` / `clear` | 会话数据读写（支持点号） |
| `push(string, mixed): bool` | 追加到数组值；原值非数组时替换为数组 |
| `all(): array` / `setData(array): void` | 整体读写 |
| `start(): bool` / `save(): bool` / `isStarted(): bool` | 生命周期 |
| `destroy(): void` | 清空数据、销毁存储并更换 ID |
| `getId` / `setId` / `getName` / `setName` | ID 与名称 |
| `validId(?string): bool` / `generateSessionId(): string` / `regenerate(bool)` | ID 校验与管理 |
| `getHandler(?string)` / `setHandler(SessionHandlerInterface)` | 存储驱动（Session 类方法） |
| `getConfig(?string, mixed)` | 读取会话配置（Session 类方法） |
