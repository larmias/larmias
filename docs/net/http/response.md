# HTTP 响应

`Larmias\HttpServer\Message\Response` 实现 `Larmias\HttpServer\Contracts\ResponseInterface`，提供快捷的响应输出方法，同时兼容 PSR-7 `ResponseInterface`。以下假设 `$response` 是从容器解析出的响应对象。

## 快捷输出方法

这些方法都会设置相应的 `Content-Type` 并写入响应体，返回 **PSR-7 响应对象**：

```php
// JSON（数据可为数组/对象/字符串）
return $response->json(['message' => 'Hello World']);
return $response->json(['status' => 'success'], 'utf-8');
return $response->json('{"name": "John"}');

// XML（第二参数为根节点名，第三参数为字符集）
return $response->xml(['user' => ['name' => 'John']]);
return $response->xml(['users' => $userList], 'data');
return $response->xml($data, 'root', 'utf-8');

// 纯文本
return $response->raw('Hello World');
return $response->raw('Hello World', 'utf-8');

// HTML（data 可接受字符串或 Stringable 对象）
return $response->html('<h1>Hello World</h1>');
```

## 文件与下载

```php
// 返回文件内容（用 FileStream 写入响应体）
return $response->file('/path/to/file.pdf');
return $response->file(new SplFileInfo('/path/to/image.jpg'));

// 下载（自动设置 Content-Disposition，不可读时抛 FileException）
return $response->download('/path/to/file.pdf');
return $response->download('/path/to/file.pdf', 'document.pdf');
```

`download()` 会设置 `content-description`、`content-type`、`content-disposition`、`content-transfer-encoding`、`pragma` 等头，并从文件扩展名推断 MIME 类型。

## 重定向

```php
return $response->redirect('/login');        // 默认 302
return $response->redirect('/dashboard', 301);
return $response->redirect('https://example.com');
```

## 设置 Cookie

```php
use Larmias\Http\Message\Cookie;

$cookie = new Cookie('theme', 'dark', 3600);   // 名称、值、过期时间戳（秒）
return $response->withCookie($cookie);
```

`withCookie()` 返回 `ResponseInterface`（可链式）。Cookie 构造签名为：

```php
new Cookie(
    string $name,
    string $value = '',
    DateTimeInterface|int|string $expire = 0,
    string $path = '/',
    string $domain = '',
    bool $secure = false,
    bool $httpOnly = true,
    bool $raw = false,
    ?string $sameSite = null
)
```

`int` 类型的 `$expire` 视为 Unix 时间戳；字符串会经 `strtotime()` 解析。

## 响应头与状态码

PSR-7 风格方法通过 `__call()` 代理到上下文中的底层响应对象，并把结果包装回 `Response` 实例，可继续链式调用：

```php
return $response->withHeader('X-Custom-Header', 'value');
return $response->withAddedHeader('X-Custom-Header', 'value');  // 不覆盖同名头
return $response->withoutHeader('X-Custom-Header');

return $response->withStatus(404);
return $response->withStatus(404, 'Not Found');
```

## 分块写入与 SSE

```php
// 分块写入：返回 bool，仅当底层响应实现 Chunkable 时成功
$ok = $response->write('data chunk');

// Server-Sent Events
return $response->sse(function ($emitter) {
    $emitter->send(['event' => 'message', 'data' => 'Hello']);
    $emitter->send(['event' => 'update', 'data' => ['time' => time()]]);
});
```

::: warning
`write()` 返回 `bool`（是否成功写入），不是响应对象——不要 `return $response->write(...)` 当作响应。`sse()` 返回带 `SseEmitter` 的响应对象，可通过 `getSseEmitter()` 取回发射器。
:::

## 组合使用

`with*` 系列方法通过 `__call()` 返回 `Response` 实例（可继续链式），而 `json()` / `xml()` 等快捷方法返回 PSR-7 响应对象（链终点）：

```php
return $response
    ->withStatus(200)
    ->withHeader('Content-Type', 'application/json')
    ->json(['message' => 'Success']);

return $response
    ->withStatus(201)
    ->withHeader('Location', '/users/123')
    ->json(['id' => 123, 'name' => 'John']);
```

## 方法速查

| 方法 | 返回 | 说明 |
|---|---|---|
| `json` / `xml` / `raw` / `html` | PSR-7 响应 | 按类型输出内容 |
| `file` / `download` | PSR-7 响应 | 文件输出/下载 |
| `redirect` | PSR-7 响应 | 重定向 |
| `sse` | PSR-7 响应 | Server-Sent Events |
| `write` | `bool` | 分块写入 |
| `withCookie` | `ResponseInterface` | 附加 Cookie |
| `getCookies` | `array` | 已附加的 Cookie |
| `withHeader` / `withStatus` 等 `with*` | `Response`（链式） | PSR-7 不可变风格设置 |

未显式定义的方法通过 `__call()` 转发给底层 PSR-7 响应对象。
