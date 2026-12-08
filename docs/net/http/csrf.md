# CSRF 防护

`larmias/http-csrf`（命名空间 `Larmias\Http\CSRF`）通过代币（token）校验防御跨站请求伪造。它依赖 Session 组件保存代币，并提供中间件与模板辅助函数。

## 安装与注册

```bash
composer require larmias/http-csrf
```

`CsrfServiceProvider` 把 `CsrfManagerInterface` 绑定到 `CsrfManager`。代币保存在 Session 中，因此使用前需启用 Session。

## 启用中间件

`Larmias\Http\CSRF\Middleware\CsrfMiddleware` 负责校验代币。可加入全局中间件（`config/middleware.php`，值即优先级）：

```php
use Larmias\Http\CSRF\Middleware\CsrfMiddleware;

'middleware' => [
    'http' => [
        CsrfMiddleware::class => 0,
    ],
],
```

也可作为路由中间件附加到路由或分组上（见「路由」文档）。

中间件的放行规则：

- 读方法（HEAD / GET / OPTIONS）直接放行；
- 命中排除路径时放行；
- 非读方法需通过代币校验，否则抛 `TokenMismatchException`。

放行时会在响应中写入 `XSRF-TOKEN` Cookie（值为当前代币），供前端 JavaScript 读取。Cookie 的过期时间取 `session.cookie_lifetime`（大于 0 时为 `time() + lifetime`，否则为会话 Cookie），`domain` 取 `session.domain`（未配置则用请求 host），`secure` 依据请求 scheme 是否为 https，路径为 `/`。

### 排除路径

排除列表默认包含 `web-tinker.path`（非空时），使用通配符匹配完整 URL 或请求路径。可继承中间件并覆写相关方法自定义排除规则。

## 代币校验

- 代币字段名默认是 `__token`，可通过 `setTokenName()` 修改；
- 校验时优先从请求输入（`input()`，或查询参数与请求体）取代币，取不到则读请求头 `X-CSRF-TOKEN`；
- Session 代币或请求代币任一为空即判失败，两者一致才放行。

## 辅助函数

三个函数均在 `Larmias\Http\CSRF` 命名空间：

```php
use function Larmias\Http\CSRF\csrf_token;
use function Larmias\Http\CSRF\csrf_token_name;
use function Larmias\Http\CSRF\csrf_field;

csrf_token();       // 当前代币字符串
csrf_token_name();  // 代币字段名，默认 __token
csrf_field();       // 完整隐藏字段
```

`csrf_field()` 输出：

```html
<input type="hidden" name="__token" value="..."/>
```

模板中的表单：

```html
<form method="POST" action="/submit">
  {{ csrf_field() }}
  <input type="text" name="name" />
  <button type="submit">提交</button>
</form>
```

AJAX 场景可在页面放一个 meta 标签，请求时带上代币：

```html
<meta name="csrf-token" content="{{ csrf_token() }}" />
```

```javascript
fetch('/api/submit', {
  method: 'POST',
  headers: {
    'Content-Type': 'application/json',
    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
  },
  body: JSON.stringify({ name: 'John' }),
})
```

## CsrfManager

`Larmias\Http\CSRF\CsrfManager` 实现 `CsrfManagerInterface`，构造函数接收 `SessionInterface`：

```php
use Larmias\Http\CSRF\CsrfManager;

$manager = new CsrfManager($session);
$manager->init();                // Session 无代币时生成
$token = $manager->getToken();   // 当前代币（?string）
$manager->regenerateToken();     // 重新生成
$manager->setTokenName('_csrf');
$name = $manager->getTokenName();
```

| 方法 | 说明 |
| --- | --- |
| `init(): void` | 初始化代币（不存在则生成） |
| `regenerateToken(): void` | 重新生成代币 |
| `getToken(): ?string` | 获取当前代币 |
| `setTokenName(string): void` / `getTokenName(): string` | 代币字段名 |

## 自定义中间件

继承 `CsrfMiddleware` 可覆写以下方法：

| 方法 | 作用 |
| --- | --- |
| `isReading(ServerRequestInterface): bool` | 判断是否为读方法（默认 HEAD / GET / OPTIONS） |
| `inExceptArray(ServerRequestInterface): bool` | 判断是否命中排除列表 |
| `tokensMatch(ServerRequestInterface): bool` | 代币校验逻辑 |
| `getCookieExpire(): int` | 计算 XSRF-TOKEN Cookie 过期时间 |
| `addCookieResponse($request, $response): ResponseInterface` | 把代币写入响应 Cookie |
| `getCsrfManager(): CsrfManagerInterface` | 获取管理器实例 |

自定义代币来源的示例：

```php
use Larmias\Http\CSRF\Middleware\CsrfMiddleware;
use Psr\Http\Message\ServerRequestInterface;

class CustomCsrfMiddleware extends CsrfMiddleware
{
    protected function tokensMatch(ServerRequestInterface $request): bool
    {
        $token = $request->getHeaderLine('X-CUSTOM-CSRF-TOKEN');
        $sessionToken = $this->getCsrfManager()->getToken();
        return $sessionToken !== null && $token !== '' && hash_equals($sessionToken, $token);
    }
}
```

## 异常处理

代币校验失败抛出 `Larmias\Http\CSRF\Exceptions\TokenMismatchException`，它继承 `HttpException`，默认消息为 `Token verification error`、默认状态码为 **500**。如需返回 403 等状态码，可在异常处理配置中指定，或自行抛出带对应状态码的异常。
