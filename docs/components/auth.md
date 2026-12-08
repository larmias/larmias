# 认证组件

认证组件（`larmias/auth`）提供基于守卫（Guard）的用户认证，内置 Session 与 Token 两种守卫，可通过契约扩展身份存储与认证方式。

## 核心概念

| 角色 | 契约 / 基类 | 职责 |
| --- | --- | --- |
| **AuthManager** | `Larmias\Auth\AuthManager` | 按配置创建并缓存守卫实例 |
| **Guard（守卫）** | `Larmias\Contracts\Auth\GuardInterface` | 对外认证入口，维护当前身份，提供 `attempt` / `check` / `user` 等 |
| **Authentication（认证器）** | `Larmias\Contracts\Auth\AuthenticationInterface` | 从请求 / 会话提取凭证，换回身份对象 |
| **IdentityRepository（身份存储）** | `Larmias\Contracts\Auth\IdentityRepositoryInterface` | 按参数查找身份对象（查库、校验密码等） |

身份对象只需实现 `IdentityInterface::getId(): string|int`。

## 安装与配置

```bash
composer require larmias/auth
```

`AuthServiceProvider` 由 `extra.larmias.providers` 自动注册，负责把上下文注入 `Auth` Facade 并注册配置发布。发布后的配置为 `config/auth.php`：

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

| 键 | 说明 |
| --- | --- |
| `default` | 默认守卫名，对应 `guards` 的键名 |
| `guards.{name}.driver` | 守卫类，需实现 `GuardInterface` |
| `guards.{name}.repository` | 身份存储类，需实现 `IdentityRepositoryInterface`。**必须配置** |
| `guards.{name}.authentication` | 认证器类，需实现 `AuthenticationInterface` |

::: warning repository 必须配置
发布的配置模板中 `repository` 为 `null`，必须替换为自己的实现类，否则取守卫时抛 `TypeError`（`Container::make(): Argument #1 ($abstract) must be of type string, null given`）。`AuthManager` 直接用 `config('auth')` 作为配置，**不会合并内置默认值**——未发布配置时 `default` 等键也不存在。
:::

同一守卫多次获取是同一个实例（按名字缓存）。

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

`Auth` 的静态调用转发到默认守卫：

```php
use Larmias\Auth\Facade\Auth;

$guard = Auth::guard('api');      // 显式取守卫
Auth::attempt($credentials);      // 等价于 Auth::guard()->attempt($credentials)
Auth::check();
Auth::user();
Auth::logout();
```

Facade 依赖启动时注入的 `ContextInterface`，管理器存于上下文键 `auth.authManager`。未注入上下文时静态调用不可用，此时直接从容器取 `AuthManager`。

### 登录与登出

```php
use Larmias\Auth\Facade\Auth;

// 用凭证登录：参数数组原样交给 repository->findIdentity()
$result = Auth::guard()->attempt([
    'email' => 'user@example.com',
    'password' => 'password',
]);
// 身份不存在返回 false；存在时返回 login() 的结果

// 已知身份时直接登录
$identity = $repository->findIdentity($id);
Auth::guard()->login($identity);

Auth::guard()->logout();
```

::: warning `attempt()` 只有一个参数
`attempt(array $params): mixed` 不存在「记住我」这类第二参数。凭证校验（如密码比对）需在 `findIdentity()` 内部完成。
:::

两种守卫的持久化行为不同：

| 守卫 | `login()` | `logout()` |
| --- | --- | --- |
| `SessionGuard` | 设置内存身份，并把 `id()` 写入 `session[守卫名]` | 清空身份并删除 `session[守卫名]`（可传参指定要删的键），返回 `bool` |
| `TokenGuard` | 只设置内存身份，返回 `true` | 只清空内存身份，返回 `true` |

`SessionGuard` 通过 `initialize(SessionInterface $session)` 注入会话；`authName` 默认为守卫名，作为 session 键。

### 认证状态

```php
use Larmias\Auth\Facade\Auth;

Auth::check();            // bool：当前守卫是否已有身份
Auth::guest();            // bool：是否未认证（check() 取反）
Auth::user();             // IdentityInterface：当前身份对象
Auth::id();               // int|string：当前身份 ID
Auth::getAuthName();      // string：当前守卫的 authName

// 手动设置 / 清除身份（不经过 login）
Auth::guard()->setUser($identity);
Auth::guard()->setUser(null);
```

::: warning
`user()` 与 `id()` 的返回类型声明为非 null，未认证（identity 为 null）时读取 `id()` 会触发错误。先用 `check()` 判断。
:::

## 请求恢复认证

主动登录（`attempt` / `login`）与请求恢复是两条独立路径。恢复认证由 `AuthenticateMiddleware` 完成：对每个指定守卫，若当前未认证，则用认证器从请求提取凭证并换回身份，成功后写入守卫；恢复后默认直接放行。

两条路径传给 `findIdentity()` 的参数结构不同，自定义存储时需兼容：

- `attempt($params)`：参数**原样**传入；
- 恢复认证：`['auth_name' => 守卫名, 'credentials' => 凭证]`（Token 认证器还含 `token_name`）。

## 认证中间件

`AuthenticateMiddleware` 默认恢复默认守卫（`guards = [null]`，`null` 表示默认守卫），不拦截请求。可继承它，覆写 `$guards` 指定守卫，并覆写 `checkAuth()` 加入未认证拦截：

```php
namespace App\Middleware;

use Larmias\Auth\Facade\Auth;
use Larmias\Auth\Middleware\AuthenticateMiddleware;
use Closure;
use Larmias\Http\Message\Response;
use Psr\Http\Message\ResponseInterface;

class ApiAuthenticateMiddleware extends AuthenticateMiddleware
{
    protected array $guards = ['api'];

    protected function checkAuth(Closure $next): ResponseInterface
    {
        if (!Auth::guard('api')->check()) {
            return new Response(401, [], 'Unauthenticated');
        }
        return $next();
    }
}
```

中间件不抛 `AuthenticationException`，也没有 `unauthenticated()` 钩子——未认证响应由你覆写的 `checkAuth()` 决定。注册到路由见 [中间件](../net/http/middleware.md)：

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

`IdentityRepositoryInterface` 只有 `findIdentity(mixed $parameter): ?IdentityInterface` 一个方法，密码校验在此完成：

```php
namespace App\Auth;

use Larmias\Contracts\Auth\IdentityInterface;
use Larmias\Contracts\Auth\IdentityRepositoryInterface;

class UserRepository implements IdentityRepositoryInterface
{
    public function findIdentity(mixed $parameter): ?IdentityInterface
    {
        // attempt() 传入的参数原样到达这里；恢复认证传入带 credentials 的数组
        $credentials = $parameter['credentials'] ?? $parameter;
        $email = $credentials['email'] ?? null;

        $user = $email ? UserModel::where('email', $email)->first() : null;
        if (!$user) {
            return null;
        }
        if (isset($credentials['password']) && !password_verify($credentials['password'], $user->password)) {
            return null;
        }

        return new UserIdentity($user->id, $user->email);
    }
}
```

契约中不存在 `findByCredentials()` / `findById()` / `validateCredentials()` 等方法，全部逻辑收敛到 `findIdentity()`。

## 自定义认证器

继承 `Authentication` 基类并实现抽象方法 `getCredentials(mixed $parameter): mixed`：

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

内置认证器：

- `SessionAuthentication`：从 `session[守卫名]` 取凭证；
- `TokenAuthentication`：从请求头取凭证，头名默认 `token`（`$config['token_name']`），改头名需自定义子类覆写该配置。

凭证为空时认证器返回 `null`，不会调用 `findIdentity()`。

## 自定义守卫

继承 `Guard` 基类，通常只需实现 `login()` / `logout()`：

```php
namespace App\Auth;

use Larmias\Auth\Guard\Guard;
use Larmias\Contracts\Auth\IdentityInterface;

class CustomGuard extends Guard
{
    public function login(IdentityInterface $identity): bool
    {
        $this->identity = $identity;
        return true;
    }

    public function logout(mixed $params = null): bool
    {
        $this->identity = null;
        return true;
    }
}
```

`attempt()`、`check()`、`guest()`、`user()`、`setUser()`、`id()`、`getAuthName()` / `setAuthName()`、`getAuthentication()` 由基类提供，无需重写。若需注入其他依赖，可定义 `initialize()` 方法（参数由容器自动注入），如 `SessionGuard` 注入 `SessionInterface`。

## 异常

认证失败异常为 `Larmias\Auth\Exceptions\AuthenticationException`（继承 `RuntimeException`，默认消息 `Unauthenticated.`，带 `getName()`）。组件本身不在守卫中抛它，未认证响应由中间件或业务层决定。
