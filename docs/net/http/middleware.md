# 中间件

Larmias 的 HTTP 中间件基于 PSR-15 `MiddlewareInterface`，并通过一个带优先级的「核心中间件」按配置或注解把中间件组装成执行链。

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

支持 `类名:参数` 形式传参，例如配置里写 `MyMiddleware:foo` 时，`foo` 会作为构造参数传给中间件。

## 中间件注解

注解位于 `Larmias\HttpServer\Annotation`，可标注在控制器类或方法上，且都可重复。

### @Middleware

`#[Middleware(...$middleware)]` 的可变参数接收多个中间件标识（字符串别名或类名）：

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

### @PriorityMiddleware

`#[PriorityMiddleware(mixed $middleware, int $priority = 0)]` 为中间件指定优先级（数字越大越先执行，默认 0）：

```php
use Larmias\HttpServer\Annotation\Controller;
use Larmias\HttpServer\Annotation\PriorityMiddleware;

#[Controller]
class UserController
{
    #[PriorityMiddleware('logging', 100)]
    #[PriorityMiddleware('auth', 50)]
    #[PriorityMiddleware('cors', 10)]
    public function profile()
    {
        return ['user' => 'profile'];
    }
}
```

::: warning 注解的处理器
框架通过 `RouteAnnotationHandler` 收集 `Middleware` / `PriorityMiddleware` 注解，并按类、方法合并到路由的中间件列表。`PriorityMiddleware` 注解在注解类里是 `Larmias\HttpServer\Annotation\PriorityMiddleware`，而底层核心中间件使用的同优先级封装是 `Larmias\Middleware\PriorityMiddleware`——写注解时用前者。
:::

## 全局中间件配置

全局中间件来自 `config/middleware.php`，按核心中间件类型分组。**值是「中间件标识 => 优先级」的映射**，不是列表：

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

    // 中间件别名：把短名映射到真实类
    'alias' => [
        'auth' => [\App\Middleware\AuthMiddleware::class],
        'cors' => [\App\Middleware\CorsMiddleware::class],
    ],
];
```

三个关键点：

1. **分组键**：`CoreMiddleware::$type` 决定读取 `middleware.{type}`，HTTP 服务用 `http`，路由核心用 `http_route`；
2. **值即优先级**：数组键是中间件（字符串或类名），值 integers 是优先级；写成列表形式时索引会被当作优先级（不太直观，建议显式写映射）；
3. **alias 别名**：`middleware.alias.名称` 映射到一个类数组，配置或注解里用短名即可引用。

优先级相同的中间件按注册顺序执行。

## 执行机制

`CoreMiddleware` 在构造时用配置中的全局中间件初始化队列，之后把路由/注解带来的中间件合并进来，按优先级排序，再交给 [Pipeline](/components/pipeline) 以洋葱模型执行。

- 中间件可以是类名、别名或 `Closure`；
- 类名会经容器解析（可构造注入），`类名:参数` 的参数会传给构造函数；
- 排序后每个中间件被包装为 `function ($request, $next)` 交给 Pipeline，因此中间件内部必须显式调用 `$handler->handle($request)` 才会继续向下。

## 路由中间件

除了注解与全局配置，路由分组也支持附加中间件：

```php
use Larmias\HttpServer\Routing\Router;

Router::middleware(['auth', 'cors'])->group(function () {
    Router::get('/admin/users', 'Admin\UserController@index');
});
```

详见「路由」文档。
