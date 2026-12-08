# CSRF 防护

`larmias/http-csrf`（命名空间 `Larmias\Http\CSRF`）通过代币（token）校验防御跨站请求伪造。它依赖 Session 组件保存代币，并提供中间件与模板辅助函数。

## 工作原理

1. `CsrfMiddleware::process()` 先调用 `CsrfManager::init()`：若 Session 中没有代币则生成一个；
2. 若请求是「读」方法（HEAD / GET / OPTIONS）、命中排除列表、或代币校验通过，则放行；
3. 放行时把代币写入 `XSRF-TOKEN` Cookie，供前端 JavaScript 读取；
4. 否则抛出 `TokenMismatchException`。

## 启用中间件

```php
use Larmias\Http\CSRF\Middleware\CsrfMiddleware;

// 全局中间件：在 config/middleware.php 的 http 分组加入（值即优先级）
'middleware' => [
    'http' => [
        CsrfMiddleware::class => 0,
    ],
],

// 或手动构造（容器、上下文、配置三个依赖）
$middleware = new CsrfMiddleware($container, $context, $config);
```

也可作为路由中间件附加到路由/分组上（见「路由」文档）。

::: warning 排除路径
`CsrfMiddleware` 内部维护一个 `$except` 列表，构造时会自动把 `web-tinker.path` 配置（非空时）加入排除。被排除的路径用 `Str::is()` 做通配符匹配，对完整 URL 或路径生效，跳过代币校验。
:::

## 代币校验细节

- 代币名默认是 `__token`（`CsrfManager::$tokenName`），可通过 `setTokenName()` 修改；
- 校验时优先从请求输入（`$request->input(代币名)`）取值，取不到则读请求头 `X-CSRF-TOKEN`；
- 最终用 `hash_equals()` 做恒定时间比较，Session 代币或请求代币任一为空即判失败。

## 辅助函数

三个函数均在 `Larmias\Http\CSRF` 命名空间，通过 `ApplicationContext` 解析 `CsrfManagerInterface`：

```php
use function Larmias\Http\CSRF\csrf_token;
use function Larmias\Http\CSRF\csrf_token_name;
use function Larmias\Http\CSRF\csrf_field;

csrf_token();       // 当前代币字符串
csrf_token_name();  // 代币字段名，默认 __token
csrf_field();       // 完整隐藏字段
```

`csrf_field()` 输出形如：

```html
<input type="hidden" name="__token" value="..."/>
```

模板中使用：

```html
<form method="POST" action="/submit">
  {{ csrf_field() }}
  <input type="text" name="name" />
  <button type="submit">提交</button>
</form>
```

AJAX 场景可在请求头带上代币（注意字段名是 `__token`）：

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

页面里放一个 meta 标签方便 JS 读取：

```html
<meta name="csrf-token" content="{{ csrf_token() }}" />
```

## CsrfManager

实现 `Larmias\Http\CSRF\Contracts\CsrfManagerInterface`，构造函数接收 `SessionInterface`：

```php
use Larmias\Http\CSRF\CsrfManager;

$manager = new CsrfManager($session);
$manager->init();               // Session 无代币时生成
$token = $manager->getToken();  // 当前代币（?string）
$manager->regenerateToken();    // 重新生成
$manager->setTokenName('_csrf');
$name = $manager->getTokenName();
```

接口方法：

| 方法 | 说明 |
|---|---|
| `init(): void` | 初始化代币（不存在则生成） |
| `regenerateToken(): void` | 重新生成代币 |
| `getToken(): ?string` | 获取当前代币 |
| `setTokenName(string): void` / `getTokenName(): string` | 代币字段名 |

`CsrfServiceProvider` 会把 `CsrfManagerInterface` 绑定到 `CsrfManager`。

## 自定义中间件

`CsrfMiddleware` 的以下保护方法可供子类覆写：

| 方法 | 作用 |
|---|---|
| `isReading(ServerRequestInterface): bool` | 判断是否为读方法（默认 HEAD/GET/OPTIONS） |
| `inExceptArray(ServerRequestInterface): bool` | 判断是否命中排除列表 |
| `tokensMatch(ServerRequestInterface): bool` | 代币校验逻辑 |
| `getCookieExpire(): int` | 计算 XSRF-TOKEN Cookie 过期时间 |
| `addCookieResponse($request, $response): ResponseInterface` | 把代币写入响应 Cookie |
| `getCsrfManager(): CsrfManagerInterface` | 从上下文获取管理器实例 |

例如自定义代币来源：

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

::: tip
`addCookieResponse()` 中构造 Cookie 使用位置参数：`new Cookie('XSRF-TOKEN', $token, $expire, $path, $domain, $secure)`。若响应对象有 `withCookie()` 方法则调用它，否则退回 `Set-Cookie` 头。
:::

## 异常处理

代币校验失败抛出 `Larmias\Http\CSRF\Exceptions\TokenMismatchException`，可交给异常处理组件统一转成 4xx 响应：

```php
use Larmias\Http\CSRF\Exceptions\TokenMismatchException;

try {
    // 触发 CSRF 校验的代码
} catch (TokenMismatchException $e) {
    // 处理校验失败
}
```
