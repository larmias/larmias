# HTTP 请求

`Larmias\HttpServer\Message\Request` 实现 `Larmias\HttpServer\Contracts\RequestInterface`（继承 PSR-7 `ServerRequestInterface`），提供便捷的参数读取方法。以下假设 `$request` 是从容器解析出的请求对象。

## 输入参数

### 查询参数（GET）

```php
$queryParams = $request->query();          // 全部查询参数
$name = $request->query('name');           // 单个（支持点号路径）
$age = $request->query('age', 18);         // 带默认值
```

### POST 数据

```php
$postData = $request->post();              // 全部解析后的请求体
$username = $request->post('username');
$password = $request->post('password', '');
```

### 路由参数

```php
$routeParams = $request->route();          // 全部路由参数
$id = $request->route('id');               // 对应 {id} 占位符
$name = $request->route('name', 'guest');
```

无路由匹配时 `route()` 返回默认值。

### 统一输入

```php
$all = $request->all();                    // 全部输入数据
$email = $request->input('email');         // 单个（支持点号路径）
$data = $request->inputs(['username', 'email']); // 取多个键
```

`all()` 与 `input()` 读取的数据按以下顺序 `array_merge`：**路由参数 → 查询参数 → 请求体**，后面的覆盖前面的；结果会缓存在上下文中，同一请求内重复读取不会重复计算。`inputs()` 可为每个键指定默认值：`inputs(['a'], ['a' => 'default'])`。

## 上传文件

```php
$avatar = $request->file('avatar');        // 单个文件（UploadedFile 或数组）
if ($request->hasFile('avatar')) {
    $file = $request->file('avatar');
}
```

::: warning
`file(string $key, $default = null)` 的键名是**必填**的，没有「取全部文件」的无参调用。要取全部上传文件请用 PSR-7 方法 `$request->getUploadedFiles()`。
:::

## 请求头与 Cookie

```php
$contentType = $request->header('Content-Type');
$userAgent = $request->header('User-Agent', 'Unknown');

$sessionId = $request->cookie('session_id');
$theme = $request->cookie('theme', 'light');
if ($request->hasCookie('user_id')) {
    $userId = $request->cookie('user_id');
}
```

`header()` / `cookie()` 的键名都是必填的。取全部请求头用 `getHeaders()`，取全部 Cookie 用 `getCookieParams()`。

## 服务器参数与请求方法

```php
$host = $request->server('HTTP_HOST');
$method = $request->server('REQUEST_METHOD');

if ($request->isMethod('GET')) { /* ... */ }
if ($request->isMethod('POST')) { /* ... */ }
```

`server(string $key, $default = null)` 的键名必填；全部服务器参数用 `getServerParams()`。`isMethod()` 内部会转大写后比较。

## 路径与 URL

```php
$path = $request->path();          // 当前路径，如 /users/profile
$pathInfo = $request->getPathInfo();
$url = $request->url();            // 不含查询串
$fullUrl = $request->fullUrl();    // 含查询串
$qs = $request->getQueryString();
```

## 判定输入存在

```php
if ($request->has('email')) { /* ... */ }
if ($request->has(['username', 'password'])) { /* 全部存在 */ }
```

`has()` 基于统一输入数据（route + query + body），支持点号路径。

## 动态属性

```php
$value = $request->foo;   // 读取上下文中设置的属性
$request->bar = 'baz';    // 写入属性
```

::: warning 与输入参数无关
`__get()` / `__set()` 读写的是请求对象上下文里的「属性」（键为 `...properties.{name}`），用于中间件之间传递数据，**不是** `$request->input()` 的语法糖。要取输入参数请用 `input()` / `query()` / `post()`。
:::

## PSR-7 接口

`Request` 完整实现了 PSR-7 `ServerRequestInterface`，因此以下标准方法均可用：

- 消息：`getProtocolVersion()` / `getHeaders()` / `getHeader()` / `getHeaderLine()` / `getBody()` 及对应的 `with*` 方法；
- 请求：`getMethod()` / `getUri()` / `getRequestTarget()` 及对应 `with*` 方法；
- 服务器请求：`getServerParams()` / `getCookieParams()` / `getQueryParams()` / `getUploadedFiles()` / `getParsedBody()` / `getAttributes()` / `getAttribute()` 及对应 `with*` 方法。

未在该类显式定义的方法会通过 `__call()` 转发给上下文中的底层 PSR-7 请求对象。
