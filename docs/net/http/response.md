# HTTP 响应

`Larmias\HttpServer\Message\Response` 实现 `Larmias\HttpServer\Contracts\ResponseInterface` 与 PSR-7 `ResponseInterface`，提供快捷的响应输出方法。以下假设 `$response` 是从容器解析出的响应对象。

## 快捷输出方法

下列方法设置对应的 `Content-Type` 与响应体，返回可直接 `return` 的响应对象：

```php
// JSON：数据可为数组、对象或 JSON 字符串
return $response->json(['message' => 'Hello']);
return $response->json(['status' => 'ok'], 'gbk');   // 第二参数指定字符集，默认 utf-8
return $response->json('{"raw":true}');              // 字符串原样输出，不再编码

// XML：第二参数为根节点名（默认 root），第三参数为字符集
return $response->xml(['user' => ['name' => 'John']]);
return $response->xml($data, 'users', 'utf-8');

// 纯文本 / HTML
return $response->raw('Hello', 'utf-8');
return $response->html('<h1>Hello</h1>');            // data 也可为 Stringable
```

对应的 `Content-Type`：`json` → `application/json`、`xml` → `application/xml`、`raw` → `text/plain`、`html` → `text/html`，均带 `; charset=`。

## 文件与下载

```php
return $response->file('/path/to/file.pdf');
return $response->file(new SplFileInfo('/path/to/image.jpg'));

return $response->download('/path/to/file.pdf');              // 文件名取原文件名
return $response->download('/path/to/file.pdf', 'document.pdf'); // 指定下载文件名
```

- `file()` 输出文件内容，不设置下载相关头。
- `download()` 按扩展名推断 MIME（无法识别时用 `application/octet-stream`），设置 `content-disposition`（含 `filename` 与 UTF-8 编码的 `filename*`）、`content-type` 等下载头；文件不可读时抛 `FileException`。

## 重定向

```php
return $response->redirect('/login');                 // 默认 302
return $response->redirect('/dashboard', 301);        // 指定状态码
return $response->redirect('https://example.com');
```

设置 `Location` 头与指定状态码。

## Cookie

```php
use Larmias\Http\Message\Cookie;

$cookie = new Cookie('theme', 'dark', 3600);   // 名称、值、过期时间（Unix 时间戳）
return $response->withCookie($cookie);
```

`withCookie()` 返回可继续链式调用的响应对象；`getCookies()` 返回已附加的 Cookie，按 `域名 → 路径 → 名称` 分组。

`Cookie` 构造签名：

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

- `$expire`：`DateTimeInterface` 取时间戳，`int` 视为 Unix 时间戳，字符串经 `strtotime()` 解析。
- `$sameSite` 支持 `lax` / `strict` / `none`（常量 `Cookie::SAMESITE_*`），其他值抛 `InvalidArgumentException`；Cookie 名称含非法字符同样抛异常。
- `$value` 为空字符串时生成删除 Cookie（`expires` 为过去时间）。

## 响应头与状态码

`with*` 方法采用不可变风格：返回新的响应对象，原对象不变，可继续链式调用：

```php
return $response
    ->withStatus(404, 'Not Found')              // 第二参数为原因短语，可省略
    ->withHeader('X-Token', 'value')            // 覆盖同名头
    ->withAddedHeader('X-Trace', 'abc')         // 追加，不覆盖同名头
    ->withoutHeader('X-Debug');
```

读取用 `getStatusCode()` / `getReasonPhrase()` / `getHeaders()` / `getHeader()` / `getHeaderLine()` / `hasHeader()` / `getBody()`。调用不存在的方法抛 `BadMethodCallException`。

## 分块写入与 SSE

```php
// 分块写入：成功返回 true，底层不支持分块时返回 false
$ok = $response->write('data chunk');

// Server-Sent Events
return $response->sse(function ($handler) {
    $handler->send('hello');                                  // 字符串作为 data 字段
    $handler->send(['event' => 'update', 'data' => ['time' => time()]]);
    $handler->end('bye');                                     // 结束并发送结尾数据
});
```

::: warning
`write()` 返回 `bool`，不是响应对象，不能 `return $response->write(...)` 当作响应。`sse()` 返回带发射器的新响应对象，原对象不受影响；可通过 `getSseEmitter()` 取回发射器。
:::

SSE 回调参数为 `Larmias\HttpServer\Handler\SseHandler`：`send()` 接受字符串或数组并格式化为 SSE 帧，`write()` 写入原始内容，`end()` 结束连接。

## 方法速查

| 方法 | 返回 | 说明 |
| --- | --- | --- |
| `json` / `xml` / `raw` / `html` | 响应对象 | 按类型输出内容 |
| `file` / `download` | 响应对象 | 文件输出 / 下载 |
| `redirect` | 响应对象 | 重定向 |
| `sse` | 响应对象 | Server-Sent Events |
| `write` | `bool` | 分块写入 |
| `withCookie` | 响应对象 | 附加 Cookie |
| `getCookies` | `array` | 已附加的 Cookie |
| `withStatus` / `withHeader` 等 `with*` | 响应对象 | 不可变设置，可链式 |
| `getHeader` / `getStatusCode` 等 `get*` | 对应值 | 读取响应信息 |
