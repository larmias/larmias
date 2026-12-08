# HTTP 服务

HTTP 服务由 `larmias/http-server` 组件提供，构建在路由系统、PSR-7 消息接口与注解系统之上，并运行于[运行容器](/core/engine.md)提供的引擎（Swoole / WorkerMan）中。

## 请求处理流程

1. 引擎收到请求，创建上下文并注入 PSR-7 的 `ServerRequestInterface` 与 `ResponseInterface`；
2. 核心中间件通过路由匹配请求，得到 `Dispatched` 结果；
3. 依次执行路由中间件，调用控制器方法或闭包；
4. 返回值经 `ResponseEmitter` 输出给客户端。

## 两种定义路由的方式

### 闭包 / 控制器绑定

通过 `Larmias\HttpServer\Routing\Router` 定义，通常写在 `routes/` 目录：

```php
use Larmias\HttpServer\Routing\Router;
use Larmias\HttpServer\Contracts\ResponseInterface;

Router::get('/', function (ResponseInterface $response) {
    return $response->raw('Hello, Larmias!');
});

Router::post('/users', [UserController::class, 'store']);
```

### 注解驱动

控制器是普通类，通过注解声明路由前缀与方法映射：

```php
use Larmias\HttpServer\Annotation\AutoController;
use Larmias\HttpServer\Annotation\GetMapping;
use Larmias\HttpServer\Contracts\ResponseInterface;

#[AutoController(prefix: '/users')]
class UserController
{
    #[GetMapping('/list')]
    public function list(ResponseInterface $response)
    {
        return $response->json(['items' => []]);
    }
}
```

可用注解：

| 注解 | 目标 | 说明 |
| --- | --- | --- |
| `#[Controller(prefix, middleware)]` | 类 | 控制器，方法需显式标注映射 |
| `#[AutoController(prefix, middleware)]` | 类 | 自动控制器，扫描标注了映射注解的方法 |
| `#[RequestMapping(path, options)]` | 方法 | GET + POST |
| `#[GetMapping]` / `#[PostMapping]` / `#[PutMapping]` / `#[DeleteMapping]` / `#[PatchMapping]` | 方法 | 对应 HTTP 方法 |
| `#[Middleware]` / `#[PriorityMiddleware]` | 类 / 方法 | 绑定中间件 |

`HttpServiceProvider` 会注册 `RequestInterface`、`ResponseInterface`、`ResponseEmitterInterface` 及路由注解处理器。

## 依赖的组件

- **PSR-7 消息**：`larmias/http-message` 提供 `Request`、`Response`、`Uri`、`Stream` 等实现；
- **路由**：`larmias/routing` 提供规则匹配、分组、命名与中间件；
- **注解**：`AutoController` 等注解由 `RouteAnnotationHandler` 在扫描阶段转换为路由规则。

## 阅读顺序

- [路由](./routing.md)：路由定义、分组、参数、命名
- [请求](./request.md)：读取输入、头信息、文件上传
- [响应](./response.md)：输出 JSON / 文本 / HTML / 文件、SSE
- [中间件](./middleware.md)：中间件定义与执行顺序
- [Session 会话管理](./session.md)
- [CSRF 防护](./csrf.md)
- [Guzzle 客户端](./guzzle.md)：在应用中发起 HTTP 请求
