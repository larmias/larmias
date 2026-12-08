# 路由

HTTP 路由通过 `Larmias\HttpServer\Routing\Router` 这个静态门面注册，底层由 `Larmias\Routing\Router` 实现（基于 FastRoute）。`HttpServiceProvider` 会在注册时初始化路由工厂。

## 基本路由

```php
use Larmias\HttpServer\Routing\Router;

Router::get('/', function () {
    return 'Hello World';
});

Router::get('/users', 'UserController@index');
Router::post('/users', 'UserController@store');
Router::put('/users/{id}', 'UserController@update');
Router::delete('/users/{id}', 'UserController@destroy');
Router::patch('/users/{id}', 'UserController@patch');
Router::head('/health', fn () => '');
```

支持的方法：`get` / `post` / `put` / `delete` / `patch` / `head`。每个方法返回 `RouterInterface`，可继续链式调用 `name()` / `prefix()` / `middleware()` 等。

路由参数用 `{id}` 占位，匹配结果可在请求对象里通过 `$request->route('id')` 读取（见「请求」文档）。

### 处理器写法

处理器可以是闭包，或 `类名@方法` 字符串；也可通过注解自动注册（见「中间件」文档与快速入门）。

## 路由分组

`group()` 的第一个参数支持多种形式：

```php
use Larmias\HttpServer\Routing\Router;

// 1) 闭包：最常用
Router::group(function () {
    Router::get('/users', 'UserController@index');
    Router::post('/users', 'UserController@store');
});

// 2) 字符串：直接作为前缀
Router::group('/api', function () {
    Router::get('/users', 'UserController@index');
});

// 3) 数组配置：一次性指定多个选项
Router::group(['prefix' => '/admin', 'middleware' => 'auth', 'namespace' => 'Admin'], function () {
    Router::get('/users', 'UserController@index');
});

// 4) 文件路径：require 该文件中的路由定义
Router::group(__DIR__ . '/routes/admin.php');
```

选项在 `collectGroup()` 阶段合并：分组的 `prefix` 与路由自身的 `prefix` 按顺序拼接，`middleware` 与 `namespace` 逐层累加。

## 路由选项

`prefix()` / `middleware()` / `namespace()` / `name()` 作用于**最近添加的路由或分组**（内部维护一个队列），因此要在对应规则或分组之后调用：

```php
use Larmias\HttpServer\Routing\Router;

// 作用于最近一条路由
Router::get('/users/{id}', 'UserController@show')->name('users.show');

// 作用于一个分组
Router::group(function () {
    Router::get('/dashboard', 'DashboardController@index');
    Router::get('/profile', 'ProfileController@index');
})->prefix('/admin')->middleware('auth')->namespace('Admin');

// 先设置再开组（作用于组内所有路由）
Router::middleware(['auth', 'admin'])->group(function () {
    Router::get('/admin/users', 'Admin\UserController@index');
});
```

::: warning 顺序很重要
`->prefix()` 这类方法必须跟在路由或 `group()` 之后；写成 `Router::prefix('/api') group(...)` 是语法错误，且同一选项重复调用容易混淆。建议统一用 `group(['prefix' => '/api'], ...)` 或 `Router::group(...)->prefix('/api')` 其中一种风格。
:::

### 路由命名

`name()` 给路由命名，之后可用 `getRule(名称)` 取回规则：

```php
Router::get('/users/{id}', 'UserController@show')->name('users.show');
$rule = Router::getRule('users.show');
```

## 多服务器路由

`addServer()` 临时切换当前服务器名，回调内的路由注册到对应服务器的路由实例：

```php
use Larmias\HttpServer\Routing\Router;

Router::addServer('websocket', function () {
    Router::get('/ws', 'WebSocketController@index');
});

Router::addServer('http', function () {
    Router::get('/', 'HomeController@index');
});
```

回调结束后自动切回 `http`。

## 获取路由实例

```php
use Larmias\HttpServer\Routing\Router;

$router = Router::getRouter();              // 当前服务器（默认 http）
$httpRouter = Router::getRouter('http');    // 指定服务器
$wsRouter = Router::getRouter('websocket');

$router->get('/custom', function () {
    return 'Custom route';
});
```

## 门面支持的静态方法

`Router` 除上表方法外，还通过 `__callStatic` 把调用转发到底层 `RouterInterface`，支持：

| 方法 | 说明 |
|---|---|
| `rule($method, $route, $handler)` | 注册任意 HTTP 方法的路由 |
| `group($option, $handler = null)` | 路由分组 |
| `prefix(string)` / `middleware($m)` / `namespace(string)` / `name(string)` | 设置最近路由/分组的选项 |
| `getRules(): array` / `getRule($name)` | 查看路由规则 |
| `dispatch($method, $route): Dispatched` | 手动调度（一般由框架调用） |

## 注解路由

除了门面注册，控制器也可用注解声明路由：`#[Controller(prefix: '/api')]`、`#[AutoController]`、`#[GetMapping]` / `#[PostMapping]` / `#[PutMapping]` / `#[DeleteMapping]` / `#[PatchMapping]` / `#[RequestMapping]`。它们由 `RouteAnnotationHandler` 统一收集并注册到路由。
