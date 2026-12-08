# HTTP 请求

`Larmias\HttpServer\Message\Request` 实现 `Larmias\HttpServer\Contracts\RequestInterface`（继承 PSR-7 `ServerRequestInterface`），提供便捷的参数读取方法。它本身不持有请求数据，而是一层门面：所有 PSR-7 方法转发给上下文中的底层 `Psr\Http\Message\ServerRequestInterface` 对象。以下假设 `$request` 是从容器解析出的请求对象。

## 输入参数

### 查询参数（GET）

```php
$queryParams = $request->query();          // 全部查询参数
$name = $request->query('name');           // 单个（支持点号路径）
$age = $request->query('age', 18);         // 带默认值
```

`query()` 无参时返回 `getQueryParams()` 全部内容；有参时通过 `data_get()` 读取，支持 `a.b.c` 点号路径和 `*` 通配符。

### POST 数据

```php
$postData = $request->post();              // 全部解析后的请求体
$username = $request->post('username');
$password = $request->post('password', '');
```

`post()` 读取的是 `getParsedBody()`，即引擎解析后的请求体，并非原始 body。若请求体是 JSON，`getParsedBody()` 的内容取决于引擎是否解析；原始内容请用 `getBody()->getContents()`（引擎层可用 `rawBody()`）。

### 路由参数

```php
$routeParams = $request->route();          // 全部路由参数
$id = $request->route('id');               // 对应 {id} 占位符
$name = $request->route('name', 'guest');
```

`route()` 从请求属性 `Dispatched::class` 中取参数。无路由匹配（属性不存在）时，无参调用返回 `null`，有参调用返回默认值。与 `query()` 不同，`route()` **不支持点号路径**，只按键名精确查找。

### 统一输入

```php
$all = $request->all();                    // 全部输入数据
$email = $request->input('email');         // 单个（支持点号路径）
$data = $request->inputs(['username', 'email']); // 取多个键
$data = $request->inputs(['a'], ['a' => 'default']);
```

`all()` / `input()` / `inputs()` 读取同一份合并数据，合并顺序为**路由参数 → 查询参数 → 请求体**（`array_merge`，后者覆盖前者）。合并结果通过上下文 `remember('http.request.getInputData', ...)` 缓存，同一请求内多次调用只计算一次。

::: warning 缓存与数据变更
合并数据只在首次调用时计算。若中途通过 `withQueryParams()` / `withParsedBody()` 等方法改写了底层请求，`input()` / `all()` 仍返回缓存的旧值。需要重新计算请清除上下文键 `http.request.getInputData`。
:::

`input()` / `query()` / `post()` 均使用 `data_get()`，支持点号路径与 `*` 通配符；`inputs()` 返回的数组以传入的键名为键，缺失键取 `$default[$key] ?? null`。

## 上传文件

```php
$avatar = $request->file('avatar');        // 单个文件（UploadedFile 或数组）
if ($request->hasFile('avatar')) {
    $file = $request->file('avatar');
}
```

- `file(string $key, $default = null)` 用 `Arr::get()` 从 `getUploadedFiles()` 中按键读取，支持点号路径；键名必填，没有「取全部文件」的无参调用。要取全部上传文件请用 PSR-7 方法 `getUploadedFiles()`。
- `hasFile()` 先取到文件，再校验其是否为 `SplFileInfo` 实例且 `getPath() !== ''`，因此空路径的上传项不视为有效文件。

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

- `header()` 先 `hasHeader()` 判断，不存在返回默认值；存在则返回 `getHeaderLine()`，同名多值以逗号拼接（如 `['a','b']` → `'a, b'`）。如需值数组请用 `getHeader()`。
- `cookie()` 用 `data_get()` 读 `getCookieParams()`，支持点号路径。`hasCookie()` 的判断标准是值**不为 `null`**，所以显式为 `null` 的 Cookie 视为不存在。
- 两者键名都必填；取全部请求头用 `getHeaders()`，取全部 Cookie 用 `getCookieParams()`。

## 服务器参数与请求方法

```php
$host = $request->server('HTTP_HOST');
$method = $request->server('REQUEST_METHOD');

if ($request->isMethod('GET')) { /* ... */ }
if ($request->isMethod('post')) { /* ... */ }
```

`server()` 用 `data_get()` 读 `getServerParams()`，支持点号路径。`isMethod()` 把传入方法转成大写后与 `getMethod()` 比较，因此大小写不敏感。`server()` 键名必填，全部参数用 `getServerParams()`。

## 路径与 URL

```php
$path = $request->path();          // "users/profile"（无前导斜杠）
$pathInfo = $request->getPathInfo(); // "/users/profile"
$url = $request->url();            // 不含查询串
$fullUrl = $request->fullUrl();    // 含规范化后的查询串
$qs = $request->getQueryString();
```

| 方法 | 行为 |
| --- | --- |
| `getPathInfo()` | 取 `getRequestTarget()`，去掉 `?` 之后的查询串；若结果非空且不以 `/` 开头则补一个 `/` |
| `path()` | `getPathInfo()` 去首尾 `/`；结果为空时返回 `/`（根路径） |
| `url()` | `(string) $this->getUri()` 去掉 `?` 及其后内容，再去掉尾部 `/` |
| `getQueryString()` | 对 URI 的 query 做 `normalizeQueryString()`：`parse_str` → `ksort` → `http_build_query`（RFC3986），即按键排序、空格编码为 `%20` |
| `fullUrl()` | `url()` 加 `?` 加 `getQueryString()`；查询串为空时不带 `?` |

::: warning path() 没有前导斜杠
`path()` 返回的是 `foo/bar` 而不是 `/foo/bar`；只有根路径才返回 `/`。需要带前导斜杠的路径请用 `getPathInfo()`。
:::

## 判定输入存在

```php
if ($request->has('email')) { /* ... */ }
if ($request->has(['username', 'password'])) { /* 全部存在 */ }
```

`has()` 基于统一输入数据（route + query + body），用 `Arr::has()` 判定：传数组时要求**所有**键都存在，支持点号路径。

## 动态属性

```php
$value = $request->foo;   // 读取上下文中设置的属性
$request->bar = 'baz';    // 写入属性
$request->lazy = fn () => 'value'; // 闭包会在写入时求值
```

::: warning 与输入参数无关
`__get()` / `__set()` 读写的是上下文里的「属性」（键为 `Larmias\HttpServer\Message\Request.properties.{name}`），用于中间件之间传递数据，**不是** `$request->input()` 的语法糖。要取输入参数请用 `input()` / `query()` / `post()`。
:::

`__set()` 写入时会经过 `value($value)`，因此闭包会立即执行并把返回值存为属性值。

## PSR-7 接口与转发

`Request` 显式实现了完整的 PSR-7 `ServerRequestInterface`，所有方法都通过内部的 `call()` 把调用转发给上下文中的底层请求对象：

- 消息：`getProtocolVersion()` / `getHeaders()` / `getHeader()` / `getHeaderLine()` / `getBody()` 及对应 `with*` 方法；
- 请求：`getMethod()` / `getUri()` / `getRequestTarget()` 及对应 `with*` 方法；
- 服务器请求：`getServerParams()` / `getCookieParams()` / `getQueryParams()` / `getUploadedFiles()` / `getParsedBody()` / `getAttributes()` / `getAttribute()` 及对应 `with*` 方法。

底层请求对象不存在目标方法时，`call()` 抛 `BadMethodCallException: Call to undefined method ...::...()`。

`Request` 还使用了 `Larmias\Macroable\Macroable` trait，可通过 `Request::macro()` 注册宏方法：

```php
use Larmias\HttpServer\Message\Request;

Request::macro('isMobile', function (): bool {
    return str_contains($this->header('User-Agent', ''), 'Mobile');
});

$request->isMobile();
```

::: warning __call() 只处理宏
`__call()` 来自 `Macroable`，只会调用已注册的宏，未注册时抛 `BadMethodCallException`。它**不会**把未知方法转发给底层 PSR-7 请求对象——所有 PSR-7 方法都已在 `Request` 中显式定义并通过 `call()` 转发。
:::

## 方法速查

| 方法 | 说明 |
| --- | --- |
| `query(?key, default)` / `post(?key, default)` | 查询参数 / 解析后请求体，无参取全部，支持点号 |
| `route(?key, default)` | 路由参数，不支持点号，无匹配返回默认值 |
| `input(key, default)` / `inputs(keys, default)` | 统一输入（route + query + body），支持点号 |
| `all()` | 全部统一输入数据（带缓存） |
| `has(keys)` | 判断统一输入中键是否存在，数组要求全部存在 |
| `file(key, default)` / `hasFile(key)` | 上传文件读取与有效性判断 |
| `header(key, default)` / `cookie(key, default)` / `hasCookie(key)` | 请求头、Cookie |
| `server(key, default)` / `isMethod(method)` | 服务器参数、请求方法判断（大小写不敏感） |
| `path()` / `getPathInfo()` | 路径（无前导斜杠 / 有前导斜杠） |
| `url()` / `fullUrl()` / `getQueryString()` / `normalizeQueryString(qs)` | URL 与规范化查询串 |
| `__get` / `__set` | 上下文属性读写（非输入参数） |
| `macro(name, closure)` / `hasMacro(name)` | 注册 / 判断宏方法（Macroable） |
