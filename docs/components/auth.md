# 认证组件

认证组件提供了用户认证功能，支持多种认证方式（Session、Token），包括用户登录、登出、权限验证等功能。

## 安装与配置

### 安装

```bash
composer require larmias/auth
```

### 配置

在配置文件中设置认证：

```php
// config/auth.php
return [
    // 默认守卫
    'default' => 'web',
    
    // 认证守卫
    'guards' => [
        'web' => [
            'driver' => \Larmias\Auth\Guard\SessionGuard::class,
            'repository' => \App\Repositories\UserRepository::class,
            'authentication' => \Larmias\Auth\Authentication\SessionAuthentication::class,
        ],
        'api' => [
            'driver' => \Larmias\Auth\Guard\TokenGuard::class,
            'repository' => \App\Repositories\UserRepository::class,
            'authentication' => \Larmias\Auth\Authentication\TokenAuthentication::class,
        ],
    ],
];
```

## 基本使用

### 获取认证守卫

```php
use Larmias\Auth\AuthManager;

$auth = $container->get(AuthManager::class);

// 获取默认守卫
$guard = $auth->guard();

// 获取指定守卫
$guard = $auth->guard('api');
```

### 用户认证

```php
use Larmias\Auth\AuthManager;

$auth = $container->get(AuthManager::class);

// 使用凭证登录
$user = $auth->guard()->attempt([
    'email' => 'user@example.com',
    'password' => 'password',
]);

// 检查是否已登录
if ($auth->guard()->check()) {
    // 用户已登录
}

// 获取当前用户
$user = $auth->guard()->user();

// 获取用户 ID
$userId = $auth->guard()->id();
```

### 用户登出

```php
use Larmias\Auth\AuthManager;

$auth = $container->get(AuthManager::class);

// 登出
$auth->guard()->logout();
```

## Session 认证

### Session 守卫配置

```php
'guards' => [
    'web' => [
        'driver' => \Larmias\Auth\Guard\SessionGuard::class,
        'repository' => \App\Repositories\UserRepository::class,
        'authentication' => \Larmias\Auth\Authentication\SessionAuthentication::class,
    ],
],
```

### Session 认证使用

```php
use Larmias\Auth\AuthManager;

$auth = $container->get(AuthManager::class);

// 使用 Session 守卫登录
$guard = $auth->guard('web');

// 尝试登录
if ($guard->attempt([
    'email' => 'user@example.com',
    'password' => 'password',
])) {
    // 登录成功
    $user = $guard->user();
}

// 记住我功能
$guard->attempt([
    'email' => 'user@example.com',
    'password' => 'password',
], true);

// 登出
$guard->logout();
```

## Token 认证

### Token 守卫配置

```php
'guards' => [
    'api' => [
        'driver' => \Larmias\Auth\Guard\TokenGuard::class,
        'repository' => \App\Repositories\UserRepository::class,
        'authentication' => \Larmias\Auth\Authentication\TokenAuthentication::class,
    ],
],
```

### Token 认证使用

```php
use Larmias\Auth\AuthManager;

$auth = $container->get(AuthManager::class);

// 使用 Token 守卫
$guard = $auth->guard('api');

// 使用 Token 登录
$token = $guard->attempt([
    'email' => 'user@example.com',
    'password' => 'password',
]);

// 使用 Token 认证
$user = $guard->user();

// 登出
$guard->logout();
```

## 用户存储

### 创建用户存储

```php
namespace App\Repositories;

use Larmias\Contracts\Auth\UserRepositoryInterface;

class UserRepository implements UserRepositoryInterface
{
    /**
     * 通过凭证查找用户
     */
    public function findByCredentials(array $credentials): ?object
    {
        // 根据凭证查找用户
        return User::where('email', $credentials['email'])->first();
    }
    
    /**
     * 通过 ID 查找用户
     */
    public function findById(int $id): ?object
    {
        // 根据 ID 查找用户
        return User::find($id);
    }
    
    /**
     * 验证密码
     */
    public function validateCredentials(object $user, array $credentials): bool
    {
        // 验证密码
        return password_verify($credentials['password'], $user->password);
    }
}
```

### 配置用户存储

```php
'guards' => [
    'web' => [
        'repository' => \App\Repositories\UserRepository::class,
    ],
],
```

## 认证中间件

### 使用认证中间件

```php
use Larmias\Auth\Middleware\AuthenticateMiddleware;

// 在路由中使用
$router->get('/dashboard', function () {
    return view('dashboard');
})->middleware(AuthenticateMiddleware::class);

// 指定守卫
$router->get('/api/user', function () {
    return response()->json(auth()->guard('api')->user());
})->middleware(AuthenticateMiddleware::class . ':api');
```

### 创建认证中间件

```php
namespace App\Middleware;

use Larmias\Auth\Middleware\AuthenticateMiddleware as BaseAuthenticateMiddleware;

class AuthenticateMiddleware extends BaseAuthenticateMiddleware
{
    /**
     * 处理未认证请求
     */
    protected function unauthenticated($request)
    {
        if ($request->expectsJson()) {
            return response()->json(['error' => 'Unauthenticated'], 401);
        }
        
        return redirect()->route('login');
    }
}
```

## 认证状态

### 检查认证状态

```php
use Larmias\Auth\AuthManager;

$auth = $container->get(AuthManager::class);

// 检查是否已认证
if ($auth->guard()->check()) {
    // 用户已认证
}

// 检查是否为访客
if ($auth->guard()->guest()) {
    // 用户未认证
}

// 检查指定用户是否已认证
if ($auth->guard()->checkUser($user)) {
    // 指定用户已认证
}
```

### 获取认证信息

```php
use Larmias\Auth\AuthManager;

$auth = $container->get(AuthManager::class);

// 获取当前用户
$user = $auth->guard()->user();

// 获取用户 ID
$userId = $auth->guard()->id();

// 获取守卫名称
$guardName = $auth->guard()->getAuthName();
```

## 高级用法

### 自定义认证守卫

```php
namespace App\Auth;

use Larmias\Auth\Guard\Guard;
use Larmias\Contracts\Auth\GuardInterface;

class CustomGuard extends Guard implements GuardInterface
{
    /**
     * 尝试认证
     */
    public function attempt(array $credentials = [], bool $remember = false): bool
    {
        // 自定义认证逻辑
        $user = $this->repository->findByCredentials($credentials);
        
        if ($user && $this->repository->validateCredentials($user, $credentials)) {
            $this->setUser($user);
            return true;
        }
        
        return false;
    }
    
    /**
     * 登出
     */
    public function logout(): void
    {
        // 自定义登出逻辑
        $this->user = null;
    }
}
```

### 自定义认证处理器

```php
namespace App\Auth;

use Larmias\Auth\Authentication\Authentication;

class CustomAuthentication extends Authentication
{
    /**
     * 设置用户
     */
    public function setUser(object $user): void
    {
        // 自定义设置用户逻辑
        session()->set('auth_user', $user->id);
    }
    
    /**
     * 获取用户
     */
    public function getUser(): ?object
    {
        // 自定义获取用户逻辑
        $userId = session()->get('auth_user');
        return $userId ? $this->repository->findById($userId) : null;
    }
    
    /**
     * 清除用户
     */
    public function clearUser(): void
    {
        // 自定义清除用户逻辑
        session()->forget('auth_user');
    }
}
```

### 使用 Facade

```php
use Larmias\Auth\Facade\Auth;

// 获取守卫
$guard = Auth::guard('api');

// 尝试登录
if (Auth::attempt(['email' => 'user@example.com', 'password' => 'password'])) {
    // 登录成功
}

// 检查认证
if (Auth::check()) {
    // 已认证
}

// 获取用户
$user = Auth::user();

// 登出
Auth::logout();
```