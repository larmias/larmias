# 路由

HTTP 路由由两层组成：底层 `larmias/routing` 基于 `nikic/fast-route` 提供注册、分组与调度；`larmias/http-server` 在其上提供静态门面 `Larmias\HttpServer\Routing\Router`、注解路由与 URL 生成。

请求进入 `HttpServer\Server::onRequest()` 后，先派发 `HttpRequestStart` 事件，再由 `Router::getRouter(服务器名)->dispatch()` 匹配路由，依次经过全局中间件、路由中间件、控制器分发，最后把结果包装成响应并派发 `HttpRequestEnd`。

## 安装与服务注册

```bash
composer require larmias/http-server
```

## 基本路由

```php
use Larmias\HttpServer\Routing\Router;

Router::get('/', fn () => 'Hello World');

Router::get('/users', 'UserController@index');
Router::post('/users', 'UserController@store');
Router::put('/users/{id}', 'UserController@update');
Router::delete('/users/{id}', 'UserController@destroy');
Router::patch('/users/{id}', 'UserController@patch');
Router::head('/health', fn () => '');
```

门面提供 `get` / `post` / `put` / `delete` / `patch` / `head` 六个方法，内部都调用底层 `rule()`。方法名会被 `strtoupper()` 转成大写。

`rule()` 的方法参数接受数组，会**为每个方法各创建一条规则**：

```php
// 生成 2 条规则：GET /test 与 POST /test
Router::rule(['GET', 'POST'], '/test', 'TestController@index');
```

`rule()` 返回 `RouterInterface`（底层 `Router` 实例），可继续链式设置选项。

### 处理器写法

处理器最终交给 `Larmias\Dispatcher` 执行，支持以下形式：

| 写法 | 示例 | 分发器 |
| --- | --- | --- |
| 闭包 / `Closure` | `fn () => 'ok'` | `Callback`，直接 `container->invoke()` |
| 类@方法字符串 | `'UserController@index'` | `Controller`，按 `@` 拆分 |
| 类@方法数组 | `[UserController::class, 'index']` | `Controller`，同上 |
| 对象 + 方法 | `[$controller, 'index']` | `Controller`，对象直接作为实例 |

`Controller` 分发器对字符串类名会拼上规则的 `namespace` 选项（`namespace . '\\' . 类名`）再通过容器 `get()` 取出实例；若数组首元素是对象则忽略 `namespace`。无法解析为数组/可调用对象时抛 `RuntimeException: controller handler parse error`。

路由占位符参数按**参数名**注入处理器：`{id}` 对应方法的 `$id`。

```php
Router::get('/user/{id}', function (string $id) {
    return $id;
});

// 控制器同理
class UserController
{
    public function show(string $id): array
    {
        return ['id' => $id];
    }
}
```

### 路由参数

占位符 `{name}` 可带正则约束，也支持 FastRoute 的可选段语法：

```php
Router::get('/user/{id:\d+}', 'UserController@show');       // 仅数字
Router::get('/post/{id:[0-9]+}[/{page:[0-9]+}]', 'Post@index'); // 可选 /页码
```

- `{id:\d+}` 只匹配数字，输入 `/user/abc` 会得到 `NOT_FOUND`；
- `[/{page:\d+}]` 表示整段可选，匹配结果里可能没有 `page` 键。

匹配到的参数写入请求属性 `Dispatched::class`，通过 `Request::route()` 读取：

```php
/** @var Larmias\HttpServer\Contracts\RequestInterface $request */
$request->route();          // 返回全部参数数组 ['id' => '123']
$request->route('id');      // 返回单个值
$request->route('page', 1); // 不存在时返回默认值
```

没有命中路由时 `getAttribute()` 为空，`route()` 直接返回默认值。

## 路由分组

`group()` 的第一个参数支持四种形式：

```php
use Larmias\HttpServer\Routing\Router;

// 1) 闭包：回调接收路由器实例
Router::group(function (Router $router) {
    $router->get('/users', 'UserController@index');
});

// 2) 字符串：作为前缀（不是文件路径时）
Router::group('/api', function () {
    Router::get('/users', 'UserController@index');
});

// 3) 数组配置：一次性指定多个选项
Router::group(['prefix' => '/admin', 'middleware' => 'auth', 'namespace' => 'Admin'], function () {
    Router::get('/users', 'UserController@index');
});

// 4) 文件路径：require_once 该文件内的路由定义
Router::group(__DIR__ . '/routes/admin.php');
```

字符串参数先用 `is_file()` 判断：是已存在文件则 `require_once` 并作为回调执行，否则当作 `prefix`。数组参数直接作为分组选项。

分组可嵌套，合并规则在 `collectGroup()` 中统一执行：

- **prefix**：按「外层分组 → 内层分组 → 规则自身 prefix → 规则路径」顺序，每段 `trim('/')` 后用 `/` 拼接，最终补上前导 `/`；
- **middleware**：外层分组在前、内层分组次之、规则自身在后，依次累加；
- **namespace**：按同样顺序用 `implode('', ...)` **直接拼接，不加分隔符**（如 `Api` + `V1` = `ApiV1`），再在分发时拼 `\"` + 类名。

```php
Router::group(['prefix' => '/api', 'namespace' => 'Api', 'middleware' => 'auth'], function () {
    Router::group(['prefix' => '/v1', 'namespace' => 'V1', 'middleware' => 'throttle'], function () {
        Router::get('/users', 'UserController@index');
    });
});
// 结果：路径 /api/v1/users，namespace = ApiV1，middleware = ['auth', 'throttle']
```

## 路由选项

`prefix()` / `name()` / `middleware()` / `namespace()` 作用于**最近添加的路由或分组**（内部维护 `$queue`），必须在对应规则或 `group()` 之后调用：

```php
Router::get('/users/{id}', 'UserController@show')->name('users.show');

Router::group(function () {
    Router::get('/dashboard', 'DashboardController@index');
})->prefix('/admin')->middleware('auth');

Router::middleware(['auth', 'admin'])->group(function () {
    Router::get('/admin/users', 'Admin\UserController@index');
});
```

- `rule()` 会把队列设为刚添加的一条或多条规则；`group()` 在回调结束后把队列设为该分组编号，因此 `group(...)->prefix()` 作用于整个分组；
- 队列为空时调用这些选项方法抛 `RouteException: Routing rule or group has not been added.`；
- `name()` 重复使用时**后者覆盖前者**：`RouteName` 以名称为键保存下标，同名查询只返回最后一条。

::: warning 必须在首次调度前完成注册
`collectGroup()` 与 `collectRoute()` 都有一次性标志（`isCollectGroup` / `isCollectRoute`）。首次 `dispatch()` 之后新增的路由或分组**不会**再合并前缀、也不会进入 FastRoute 分派器，因此匹配不到。请在首次请求到来前注册完所有路由。
:::

### 命名路由与规则查询

```php
Router::get('/users/{id}', 'UserController@show')->name('users.show');

$rule = Router::getRule('users.show'); // 按名称
$rule = Router::getRule(0);            // 按下标
$all  = Router::getRules();            // 全部 Rule[]
```

- 未命名的规则，`getName()` 返回 `方法::路径`，例如 `GET::/users/{id}`；
- 名称或下标不存在时 `getRule()` 返回 `null`；
- `Rule::toArray()` 可导出 `method`、`route`、`handler`、`groupNumbers`、`option`。

### URL 生成

`Larmias\HttpServer\Routing\Url` 把命名路由或路径反向生成完整 URL，配合 `url()` / `url_string()` 使用：

```php
use function Larmias\HttpServer\url;
use function Larmias\HttpServer\url_string;
use Larmias\HttpServer\Routing\Url;

Router::get('/user/{id}', 'UserController@show')->name('user.show');

(string) url('user.show', ['id' => 5]);   // 通过名称取回 /user/{id} 再替换
url_string('/user/{id}', ['id' => 5]);    // https://当前域名/user/5

Url::setConfig(['domain' => 'https://cdn.example.com', 'suffix' => '.html']);
```

`build()` 的行为：

- `parseUrl()` 先用 `Router::getRule($url)` 尝试按名称解析成真实路径；
- `{var}` 为必需参数，缺失时抛 `InvalidArgumentException`；`[/{var}]` 为可选段，有值时才加 `/`；
- 域名优先级：显式 `domain()` → URL 中的 host/scheme/port → `Url::setConfig()` → 当前请求的 host/scheme；80/443 端口被省略；
- 后缀 `suffix` 无 `.` 时自动补，仅在路径非空、不以 `/` 结尾且无扩展名时追加；
- 查询参数用 RFC3986 编码（`%20` 而非 `+`），URL 自带 query 与传入 vars 合并；fragment 原样保留。

## 多服务器路由

`addServer()` 临时切换当前服务器名，回调内的路由注册到对应服务器的路由实例：

```php
Router::addServer('websocket', function () {
    Router::get('/ws', 'WebSocketController@index');
});

Router::addServer('http', function () {
    Router::get('/', 'HomeController@index');
});
```

回调执行完把服务器名重置为 `http`。底层 `HttpServer\Server::onWorkerStart()` 会把 `$worker->getName()` 记录为服务器名，调度时取 `Router::getRouter($serverName)`。因此注解路由若注册到非默认服务器，需要与 worker 名一致才能命中。

::: warning 回调异常不会恢复服务器名
`addServer()` 没有 `try/finally`，若回调抛出异常，静态服务器名会停留在异常发生时的值，后续路由注册可能落到错误的实例。请确保回调自身不抛异常。
:::

### 获取路由实例

```php
$router = Router::getRouter();           // 当前服务器（默认 http）
$httpRouter = Router::getRouter('http'); // 指定服务器
$wsRouter = Router::getRouter('websocket');

$router->get('/custom', fn () => 'Custom route');
```

`getRouter()` 按服务器名懒加载并缓存实例，工厂每次 `make()` 都创建新的 `Router`，不同服务器之间规则互不影响。

## 注解路由

控制器也可用注解声明路由。类级注解决定路由来源，方法级注解定义具体映射。

```php
use Larmias\HttpServer\Annotation\Controller;
use Larmias\HttpServer\Annotation\GetMapping;
use Larmias\HttpServer\Annotation\PostMapping;
use Larmias\HttpServer\Annotation\Middleware;

#[Controller(prefix: '/api', middleware: ['auth'])]
class UserController
{
    #[GetMapping('/users', ['name' => 'users.index'])]
    public function index(): array
    {
        return [];
    }

    #[PostMapping('/users')]
    #[Middleware('throttle')]
    public function store(): array
    {
        return [];
    }
}
```

| 注解 | 目标 | 参数 | 说明 |
| --- | --- | --- | --- |
| `#[Controller]` | 类 | `prefix`、`middleware` | 只收集带映射注解的方法 |
| `#[AutoController]` | 类 | `prefix`、`middleware` | 为**所有 public 方法**自动生成 GET+POST 路由，路径为 `/方法名` |
| `#[GetMapping]` / `#[PostMapping]` / `#[PutMapping]` / `#[DeleteMapping]` / `#[PatchMapping]` | 方法 | `path`、`options` | 单一 HTTP 方法 |
| `#[RequestMapping]` | 方法 | `path`、`options` | 默认 `['GET', 'POST']` |
| `#[Mapping]` | — | `methods`、`path`、`options` | 以上映射注解的抽象基类 |
| `#[Middleware]` | 类、方法，可重复 | 可变参数 | 类级作用于分组，方法级作用于单条路由 |

要点：

- 映射注解的 `options['name']` 会成为路由名，其余选项不参与路由注册；
- `#[Middleware]` 可重复声明，多个注解的中间件依次合并；传入数组 `[中间件, 优先级]` 时会转成 `Larmias\Middleware\PriorityMiddleware`；
- `AutoController` 通过反射取 `ReflectionMethod::IS_PUBLIC`，包括继承来的 public 方法；
- 类级 `prefix` 经 `RouteAnnotationHandlerInterface::buildControllerPrefix()` 处理，默认原样返回，可替换处理器实现来改写（例如驼峰转连字符）；
- `HttpServiceProvider` 注册的注解列表**不含** `#[PriorityMiddleware]`，该类虽有定义但当前不会自动参与路由收集；需要优先级时请用 `#[Middleware([中间件, 优先级])]`。

注解由 `Annotation` 组件在服务发现扫描阶段统一收集：`Annotation::handle()` 遍历收集结果，按注解类找到处理器，先对所有条目调用 `collect()`，再对每个处理器调用一次 `handle()` 完成注册。

## 调度与响应

`Router::dispatch($method, $path)` 返回 `Dispatched`，其 `status` 使用 FastRoute 常量：

| 常量 | 值 | 含义 |
| --- | --- | --- |
| `FastRoute\Dispatcher::NOT_FOUND` | 0 | 未匹配到路径 |
| `FastRoute\Dispatcher::FOUND` | 1 | 匹配成功，`rule` 与 `params` 可用 |
| `FastRoute\Dispatcher::METHOD_NOT_ALLOWED` | 2 | 路径存在但方法不匹配 |

空路径 `''` 在调度时按 `/` 处理。`Server::dispatchRouter()` 对非 `FOUND` 的结果抛异常：

- `NOT_FOUND` → `RouteNotFoundException`；
- 其他（方法不允许）→ `RouteMethodNotAllowedException`。

两者的 `statusCode` 分别为 `404` 与 `405`；方法不允许时响应会附带 `Allow` 头列出允许的请求方法。

处理器返回值由 `wrapResultAsResponse()` 转换：

| 返回值 | 处理 |
| --- | --- |
| `Psr\Http\Message\ResponseInterface` | 直接使用 |
| `array` / `Larmias\Contracts\Arrayable` | `application/json` |
| `Larmias\Contracts\Jsonable` | `application/json`，取 `toJson()` |
| `string` | `text/plain` |
| 其他 | 转为字符串；若已有 `content-type` 则保留 |

`HEAD` 请求不会发送响应体。

## 门面方法速查

`Larmias\HttpServer\Routing\Router` 除上述显式方法外，还通过 `__callStatic` 转发到底层 `RouterInterface`：

| 方法 | 说明 |
| --- | --- |
| `init(RouterFactoryInterface)` | 注入路由工厂（由服务提供者调用） |
| `get` / `post` / `put` / `delete` / `patch` / `head` | 注册对应方法的路由 |
| `rule($method, $route, $handler)` | 注册任意方法；`$method` 可为数组 |
| `group($option, $handler = null)` | 路由分组 |
| `prefix` / `middleware` / `namespace` / `name` | 设置最近路由/分组的选项 |
| `getRules(): array` / `getRule($name)` | 查询规则 |
| `getRouter(?string $serverName)` | 获取指定服务器的路由实例 |
| `addServer(string $serverName, callable $callback)` | 临时切换服务器名 |
| `dispatch($method, $route): Dispatched` | 手动调度（一般由框架调用） |

底层 `Larmias\Routing\Router` 还提供 `collectGroup()`（合并分组选项）和 `collectRoute()`（构建 FastRoute 分派器），均为一次性公开方法，通常无需手动调用。
