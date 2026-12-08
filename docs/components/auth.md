# 认证组件

认证组件（`larmias/auth`）提供基于守卫（Guard）的用户认证能力，内置 Session 与 Token 两种守卫，并可通过契约扩展身份存储与认证方式。

## 核心概念

组件把一次认证拆成四个角色，理解它们的关系是使用本组件的前提：

| 角色 | 契约 / 基类 | 职责 |
| --- | --- | --- |
| **AuthManager** | `Larmias\Auth\AuthManager` | 按配置创建并缓存守卫实例 |
| **Guard（守卫）** | `Larmias\Contracts\Auth\GuardInterface` | 对外的认证入口，维护当前身份，提供 `attempt` / `check` / `user` 等 |
| **Authentication（认证器）** | `Larmias\Contracts\Auth\AuthenticationInterface` | 从请求上下文提取凭证（如 session 值、请求头 token），换回身份对象 |
| **IdentityRepository（身份存储）** | `Larmias\Contracts\Auth\IdentityRepositoryInterface` | 按参数查找身份对象（查库、校验密码等） |

身份对象只需实现 `IdentityInterface::getId(): string|int`。

## 安装与配置

```bash
composer require larmias/auth
```

服务提供者 `AuthServiceProvider` 会在启动时把上下文注入 `Auth` Facade，并注册配置发布。发布后的配置为 `config/auth.php`：

```php
use function Larmias\Support\env;

return [
    'default' => env('AUTH_GUARD', 'web'),
    'guards' => [
        'web' => [
            'driver' => \Larmias\Auth\Guard\SessionGuard::class,
            'repository' => \App\Auth\UserRepository::class,
            'authentication' => \Larmias\Auth\Authentication\SessionAuthentication::class,
        ],
        'api' => [
            'driver' => \Larmias\Auth\Guard\TokenGuard::class,
            'repository' => \App\Auth\UserRepository::class,
            'authentication' => \Larmias\Auth\Authentication\TokenAuthentication::class,
        ],
    ],
];
```

配置项说明：

| 键 | 说明 |
| --- | --- |
| `default` | 默认守卫名，对应 `guards` 的键名；默认 `web` |
| `guards.{name}.driver` | 守卫类，需实现 `GuardInterface` |
| `guards.{name}.repository` | 身份存储类，需实现 `IdentityRepositoryInterface`。**必须配置**，缺失时创建守卫会抛 `InvalidArgumentException` |
| `guards.{name}.authentication` | 认证器类，需实现 `AuthenticationInterface` |

`AuthManager::guard()` 会按名字创建守卫并缓存，同一守卫多次获取是同一个实例。创建时会把 `name` 注入认证器配置的 `auth_name`，并调用守卫的 `setAuthName()`。

## 基本使用

### 获取守卫

```php
use Larmias\Auth\AuthManager;

/** @var AuthManager $auth */
$auth = $container->get(AuthManager::class);

$guard = $auth->guard();        // 默认守卫
$guard = $auth->guard('api');   // 指定守卫
```

### 使用 Facade

`Auth` Facade 的静态调用会转发到默认守卫（`__callStatic` 转发到 `guard()->{$name}(...$args)`）：

```php
use Larmias\Auth\Facade\Auth;

$guard = Auth::guard('api');      // 显式取守卫
Auth::attempt($credentials);      // 等价于 Auth::guard()->attempt($credentials)
Auth::check();
Auth::user();
Auth::logout();
```

Facade 依赖启动时注入的 `ContextInterface`。`Auth::guard()` 从上下文键 `auth.authManager` 取管理器；未注入上下文时静态调用不可用，此时请直接从容器取 `AuthManager`。

### 登录与登出

```php
use Larmias\Auth\Facade\Auth;

// 用凭证登录：把数组原样交给 repository->findIdentity()
$result = Auth::guard()->attempt([
    'email' => 'user@example.com',
    'password' => 'password',
]);
// 身份不存在时返回 false；存在时返回 login() 的结果（bool）

// 已知身份时可直接登录
$identity = $repository->findIdentity($id);
Auth::guard()->login($identity);

// 登出（Session 守卫会删除 session，Token 守卫只清空内存身份）
Auth::guard()->logout();
```

::: warning 注意 `attempt()` 的签名
`attempt(array $params): mixed` **只有一个参数**，不存在「记住我」第二个布尔参数。传入的 `$params` 会原样传给 `findIdentity()`，凭证校验（如密码比对）需在 `findIdentity()` 内部完成。
:::

两种守卫的 `login()` / `logout()` 行为不同：

| 守卫 | `login()` | `logout()` |
| --- | --- | --- |
| `SessionGuard` | 设置内存身份，并把 `id()` 写入 `session[authName]` | 清空身份，删除 `session[authName]`（可传参指定要删的键），返回 `bool` |
| `TokenGuard` | 只设置内存身份，返回 `true` | 只清空内存身份，返回 `true` |

`authName` 默认是守卫名（由 `AuthManager` 注入），`SessionGuard` 用它作为 session 键。

### 认证状态

```php
use Larmias\Auth\Facade\Auth;

Auth::check();   // bool：当前守卫是否已有身份
Auth::guest();   // bool：是否未认证（check() 取反）
Auth::user();    // IdentityInterface：当前身份对象
Auth::id();      // int|string：当前身份 ID
Auth::getAuthName();  // string：当前守卫的 authName

// 手动设置 / 清除身份（不经过 login）
Auth::guard()->setUser($identity);
Auth::guard()->setUser(null);
```

::: warning
`user()` 与 `id()` 的返回类型声明为非 null，内部直接访问 `$this->identity`。守卫尚未认证（identity 为 null）时调用 `id()` 会触发错误；`check()` 为 `false` 时不应读取 `user()` / `id()`。
:::

## 认证链路

组件里有两条不同的认证链路，容易混淆：

**1. 主动登录（`attempt` / `login`）**——用于登录接口：

```
attempt($params)
  → repository->findIdentity($params)      // 参数原样传入，自行校验密码
  → login($identity)                        // SessionGuard 写入 session / TokenGuard 设内存
```

**2. 请求恢复认证（中间件）**——用于每个请求从环境还原身份：

```
AuthenticateMiddleware::process()
  → setAuthManager()                        // 确保 Facade 有管理器
  → Authenticate::authenticate($request, $guards)
      → 对每个守卫：若 guest()，调用 authentication->authenticate($request)
          → getCredentials($request)        // 从 session / token 头提取凭证
          → repository->findIdentity(array_merge(config, ['credentials' => $凭证]))
      → 有身份则 guard->setUser($identity)
  → checkAuth(fn() => $handler->handle($request))
```

注意两条链路传给 `findIdentity()` 的参数结构不同：`attempt()` 原样传参；`Authentication::authenticate()` 传的是 `['auth_name' => ..., 'credentials' => 凭证]`。自定义 `findIdentity()` 时要兼容这两种结构。

## 认证中间件

`AuthenticateMiddleware` 默认从配置的默认守卫（`guards = [null]`）恢复身份，恢复后直接放行（`checkAuth()` 默认只调用 `$next()`）。可以继承它，覆写 `$guards` 指定守卫，或覆写 `checkAuth()` 加入未认证拦截：

```php
namespace App\Middleware;

use Larmias\Auth\Middleware\AuthenticateMiddleware;
use Closure;
use Psr\Http\Message\ResponseInterface;

class ApiAuthenticateMiddleware extends AuthenticateMiddleware
{
    // 指定要恢复身份的守卫（null 表示默认守卫）
    protected array $guards = ['api'];

    protected function checkAuth(Closure $next): ResponseInterface
    {
        if (!\Larmias\Auth\Facade\Auth::guard('api')->check()) {
            // 返回 401 响应（按你的响应封装方式构造）
            return new \Larmias\Http\Message\Response(401, [], 'Unauthenticated');
        }
        return $next();
    }
}
```

::: tip
中间件只做「恢复身份 + 放行/拦截」，它不会抛 `AuthenticationException`，也没有 `unauthenticated()` 之类的钩子——未认证时的响应完全由你覆写的 `checkAuth()` 决定。
:::

注册到路由时按中间件配置语法使用（见 [中间件](../net/http/middleware.md)）：

```php
Router::get('/api/user', [UserController::class, 'index'])
    ->middleware(ApiAuthenticateMiddleware::class);
```

## 自定义身份与存储

### 身份对象

```php
namespace App\Auth;

use Larmias\Contracts\Auth\IdentityInterface;

class UserIdentity implements IdentityInterface
{
    public function __construct(
        public readonly int $id,
        public readonly string $email,
    ) {}

    public function getId(): string|int
    {
        return $this->id;
    }
}
```

### 身份存储

`IdentityRepositoryInterface` 只有 `findIdentity(mixed $parameter): ?IdentityInterface` 一个方法。密码校验需在此方法内部完成：

```php
namespace App\Auth;

use Larmias\Contracts\Auth\IdentityInterface;
use Larmias\Contracts\Auth\IdentityRepositoryInterface;

class UserRepository implements IdentityRepositoryInterface
{
    public function findIdentity(mixed $parameter): ?IdentityInterface
    {
        // attempt() 传入的 $params 原样到达这里，例如 ['email' => ..., 'password' => ...]
        // 请求恢复认证传入 ['auth_name' => ..., 'credentials' => <session值或token>]
        $credentials = $parameter['credentials'] ?? $parameter;
        $email = $credentials['email'] ?? null;

        $user = $email ? UserModel::where('email', $email)->first() : null;

        // 恢复认证时 credentials 是 id 字符串，没有密码字段
        if (!$user) {
            return null;
        }
        if (isset($credentials['password'])) {
            if (!password_verify($credentials['password'], $user->password)) {
                return null;
            }
        }

        return new UserIdentity($user->id, $user->email);
    }
}
```

::: warning
契约中**不存在** `findByCredentials()` / `findById()` / `validateCredentials()` 等方法，全部逻辑都收敛到 `findIdentity()` 一个入口。
:::

## 自定义认证器

认证器负责从请求里提取凭证。基类 `Authentication` 已实现 `authenticate()`，子类只需实现抽象方法 `getCredentials(mixed $parameter): mixed`：

```php
namespace App\Auth;

use Larmias\Auth\Authentication\Authentication;
use Psr\Http\Message\ServerRequestInterface;

class HeaderAuthentication extends Authentication
{
    public function getCredentials(mixed $parameter): mixed
    {
        /** @var ServerRequestInterface $parameter */
        return $parameter->getHeaderLine('X-Auth-Token');
    }
}
```

内置的两个认证器：

- `SessionAuthentication::getCredentials()` 从 `session[auth_name]` 取凭证；
- `TokenAuthentication::getCredentials()` 从请求头的 `token_name`（默认 `token`）取凭证，需覆写 `$config['token_name']` 可改头名。

认证器的 `authenticate()` 拿到凭证后，会以 `['auth_name' => ..., 'credentials' => 凭证]` 调用 `findIdentity()`；凭证为空时返回 `null`。

## 自定义守卫

继承 `Guard` 基类时，它会通过构造函数注入 `container`、`repository`、`authentication`，并在存在 `initialize()` 方法时由容器调用（因此可用方法参数注入依赖，如 `SessionGuard::initialize(SessionInterface $session)`）。通常只需实现 `login()` / `logout()`：

```php
namespace App\Auth;

use Larmias\Auth\Guard\Guard;
use Larmias\Contracts\Auth\IdentityInterface;

class CustomGuard extends Guard
{
    public function login(IdentityInterface $identity): bool
    {
        $this->identity = $identity;
        // 自定义持久化逻辑，例如写入缓存
        return true;
    }

    public function logout(mixed $params = null): bool
    {
        $this->identity = null;
        // 自定义清除逻辑
        return true;
    }
}
```

`attempt()`、`check()`、`guest()`、`user()`、`setUser()`、`id()`、`getAuthName()`、`setAuthName()`、`getAuthentication()` 都由基类提供，无需重写。守卫实现 `GuardInterface`。

## 服务与异常

`AuthServiceProvider` 在 `boot()` 中：

- 注入 `ContextInterface` 到 `Auth` Facade（若容器中存在）；
- 注册配置发布：`publish/auth.php` → `config/auth.php`。

认证失败相关异常为 `Larmias\Auth\Exceptions\AuthenticationException`，组件本身不在守卫里抛它——未认证响应由中间件/业务层决定。
