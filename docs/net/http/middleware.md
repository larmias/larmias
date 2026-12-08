# 中间件

Larmias 的 HTTP 中间件基于 PSR-15 `MiddlewareInterface`，支持全局配置、注解和路由分组三种注册方式，按优先级组成执行链。

## 创建中间件

实现 PSR-15 接口即可：

```php
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class ExampleMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // 请求处理前
        $response = $handler->handle($request);
        // 响应处理后
        return $response;
    }
}
```

中间件必须显式调用 `$handler->handle($request)` 才会继续执行后续中间件与路由处理器。

## 全局中间件配置

配置位于 `config/middleware.php`，按核心中间件类型分组，值为「中间件标识 => 优先级」的**映射**：

```php
// config/middleware.php
return [
    // HTTP 服务全局中间件
    'http' => [
        \App\Middleware\CorsMiddleware::class => 100,
        'trace' => 50,
    ],

    // HTTP 路由核心中间件
    'http_route' => [
        \App\Middleware\RouteMiddleware::class => 0,
    ],

    // 中间件别名：短名 => 字符串标识（可带 :参数）
    'alias' => [
        'auth' => \App\Middleware\AuthMiddleware::class,
        'cors' => \App\Middleware\CorsMiddleware::class . ':allow-all',
    ],
];
```

- `http` 组作用于整个 HTTP 请求（路由匹配前后），`http_route` 组作用于路由匹配后的处理器调用；
- 键为中间件标识（类名或别名），值为整数优先级；写成列表时数组索引会被当作优先级；
- `alias` 的值必须是**字符串**，不能是数组；
- 优先级数值越大越先执行，相同优先级按注册顺序执行。

### 标识与参数

中间件标识支持三种写法：

```php
'auth'                                   // 别名
\App\Middleware\AuthMiddleware::class    // 类名
'auth:admin,guest'                       // 标识 + 参数，逗号分隔
```

`类名:参数` 或别名中带 `:参数` 时，参数会在调用时作为额外参数传给中间件的 `process()` 方法（如 `process($request, $handler, ...$params)`），而非构造函数。别名自带参数时，调用处显式写的参数会覆盖别名中的默认参数。也可直接使用闭包作为中间件。

## 中间件注解

注解位于 `Larmias\HttpServer\Annotation`，可标注在控制器类或方法上。

### @Middleware

`#[Middleware(...$middleware)]` 的可变参数接收多个中间件标识（别名或类名），可重复声明：

```php
use Larmias\HttpServer\Annotation\Controller;
use Larmias\HttpServer\Annotation\Middleware;

#[Controller]
#[Middleware('auth', 'cors')]   // 类级：作用于整个控制器
class UserController
{
    #[Middleware('admin')]       // 方法级：作用于单个方法
    public function adminOnly()
    {
        return ['admin' => 'data'];
    }
}
```

类级与方法级的中间件会合并到对应路由：类级先、方法级后。

### 带优先级的注解

中间件项支持用数组 `[中间件, 优先级]` 指定优先级（默认 `0`）：

```php
#[Controller]
class UserController
{
    #[Middleware(['logging', 100], ['auth', 50], ['cors', 10])]
    public function profile()
    {
        return ['user' => 'profile'];
    }
}
```

::: warning
`Larmias\HttpServer\Annotation\PriorityMiddleware` 注解类虽有定义，但当前未注册到路由注解处理器，单独使用不会生效。请按上面的数组形式在 `#[Middleware]` 中指定优先级。
:::

## 路由中间件

路由分组也可附加中间件，详见「路由」文档：

```php
use Larmias\HttpServer\Routing\Router;

Router::middleware(['auth', 'cors'])->group(function () {
    Router::get('/admin/users', 'Admin\UserController@index');
});
```

## 方法速查

| 方法 | 说明 |
| --- | --- |
| `import(array $middleware)` | 导入一批中间件（标识 => 优先级） |
| `set(array $middleware)` | 设置当前中间件队列，并与全局中间件合并 |
| `push(string\|Closure $middleware, int $priority = 0)` | 在队列尾部追加一个中间件 |
| `dispatch(mixed $passable, Closure $handler)` | 按队列执行中间件 |
| `all(): array` | 返回按优先级降序排列后的中间件列表 |
