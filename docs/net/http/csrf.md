# CSRF 防护

CSRF（Cross-Site Request Forgery，跨站请求伪造）防护组件提供了防止跨站请求伪造攻击的功能，通过生成和验证令牌来保护应用程序的安全性。

## 基本使用

### 启用 CSRF 中间件

在路由或全局中间件中启用 CSRF 中间件：

```php
use Larmias\Http\CSRF\Middleware\CsrfMiddleware;

// 在路由组中启用
$route->group(['middleware' => CsrfMiddleware::class], function ($route) {
    $route->post('/submit', 'Controller@submit');
    $route->put('/update', 'Controller@update');
    $route->delete('/delete', 'Controller@delete');
});

// 或者在全局中间件中启用
$app->middleware(CsrfMiddleware::class);
```

### 在表单中添加 CSRF 令牌

在 HTML 表单中添加 CSRF 令牌字段：

```html
<form method="POST" action="/submit">
  <!-- 使用辅助函数生成 CSRF 字段 -->
  {{ csrf_field() }}

  <div class="form-group">
    <label for="name">姓名</label>
    <input type="text" id="name" name="name" class="form-control" />
  </div>

  <button type="submit" class="btn btn-primary">提交</button>
</form>
```

### 在 AJAX 请求中添加 CSRF 令牌

对于 AJAX 请求，可以通过 HTTP 头或表单数据传递 CSRF 令牌：

```javascript
// 方法1：通过 HTTP 头传递
fetch('/api/submit', {
  method: 'POST',
  headers: {
    'Content-Type': 'application/json',
    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
  },
  body: JSON.stringify({
    name: 'John Doe',
  }),
})

// 方法2：通过表单数据传递
const formData = new FormData()
formData.append('_token', document.querySelector('meta[name="csrf-token"]').getAttribute('content'))
formData.append('name', 'John Doe')

fetch('/api/submit', {
  method: 'POST',
  body: formData,
})
```

### 在 HTML 头部添加 CSRF 令牌

在 HTML 头部添加 CSRF 令牌，方便 JavaScript 获取：

```html
<!DOCTYPE html>
<html>
  <head>
    <meta charset="UTF-8" />
    <meta name="csrf-token" content="{{ csrf_token() }}" />
    <title>CSRF 示例</title>
  </head>
  <body>
    <!-- 页面内容 -->
  </body>
</html>
```

## API 参考

### CsrfManagerInterface

CSRF 管理器接口，提供了 CSRF 令牌管理的核心功能：

```php
use Larmias\Http\CSRF\Contracts\CsrfManagerInterface;

interface CsrfManagerInterface
{
    /**
     * 初始化 CSRF 令牌
     */
    public function init(): void;

    /**
     * 重新生成令牌
     */
    public function regenerateToken(): void;

    /**
     * 获取当前令牌
     */
    public function getToken(): ?string;

    /**
     * 设置令牌名称
     */
    public function setTokenName(string $tokenName): void;

    /**
     * 获取令牌名称
     */
    public function getTokenName(): string;
}
```

### CsrfManager

CSRF 管理器的默认实现：

```php
use Larmias\Http\CSRF\CsrfManager;
use Larmias\Contracts\SessionInterface;

$session = $container->get(SessionInterface::class);
$csrfManager = new CsrfManager($session);

// 初始化 CSRF 令牌
$csrfManager->init();

// 获取当前令牌
$token = $csrfManager->getToken();

// 重新生成令牌
$csrfManager->regenerateToken();

// 设置令牌名称
$csrfManager->setTokenName('_token');

// 获取令牌名称
$tokenName = $csrfManager->getTokenName();
```

### CsrfMiddleware

CSRF 中间件，用于自动验证请求中的 CSRF 令牌：

```php
use Larmias\Http\CSRF\Middleware\CsrfMiddleware;

$middleware = new CsrfMiddleware($container, $context, $config);

// 处理请求
$response = $middleware->process($request, $handler);
```

## 辅助函数

CSRF 组件提供了几个方便的辅助函数：

### csrf_token()

获取当前 CSRF 令牌：

```php
// 在模板中使用
$token = csrf_token();
echo '<input type="hidden" name="_token" value="' . $token . '">';
```

### csrf_token_name()

获取 CSRF 令牌的名称：

```php
// 获取令牌名称
$tokenName = csrf_token_name();
echo '<input type="hidden" name="' . $tokenName . '" value="' . csrf_token() . '">';
```

### csrf_field()

生成完整的 CSRF 令牌 HTML 字段：

```php
// 直接输出 HTML 字段
echo csrf_field();
// 输出: <input type="hidden" name="__token" value="abcdef123456"/>
```

### 自定义令牌验证

如果需要自定义令牌验证逻辑，可以继承 CsrfMiddleware 并重写相关方法：

```php
use Larmias\Http\CSRF\Middleware\CsrfMiddleware;
use Psr\Http\Message\ServerRequestInterface;

class CustomCsrfMiddleware extends CsrfMiddleware
{
    /**
     * 自定义令牌匹配逻辑
     */
    protected function tokensMatch(ServerRequestInterface $request): bool
    {
        // 自定义验证逻辑
        $token = $this->getTokenFromRequest($request);
        $sessionToken = $this->getCsrfManager()->getToken();

        // 可以添加额外的验证逻辑
        if (!$this->validateTokenFormat($token)) {
            return false;
        }

        return hash_equals($sessionToken, $token);
    }

    /**
     * 自定义令牌获取逻辑
     */
    protected function getTokenFromRequest(ServerRequestInterface $request): string
    {
        // 从请求头获取
        $token = $request->getHeaderLine('X-CSRF-TOKEN');
        if ($token) {
            return $token;
        }

        // 从 POST 数据获取
        $inputData = array_merge($request->getQueryParams(), (array)$request->getParsedBody());
        return $inputData[$this->getCsrfManager()->getTokenName()] ?? '';
    }

    /**
     * 验证令牌格式
     */
    protected function validateTokenFormat(string $token): bool
    {
        // 自定义令牌格式验证
        return strlen($token) >= 32;
    }
}
```

### 自定义 Cookie 设置

可以自定义 CSRF 令牌 Cookie 的设置：

```php
use Larmias\Http\CSRF\Middleware\CsrfMiddleware;
use Larmias\Http\Message\Cookie;

class CustomCookieCsrfMiddleware extends CsrfMiddleware
{
    /**
     * 自定义 Cookie 添加逻辑
     */
    protected function addCookieResponse(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $token = $this->getCsrfManager()->getToken();
        if (!$token) {
            return $response;
        }

        $uri = $request->getUri();
        $path = '/';
        $secure = strtolower($uri->getScheme()) === 'https';
        $domain = $this->config->get('session.domain') ?: $uri->getHost();

        // 自定义 Cookie 设置
        $cookie = new Cookie('XSRF-TOKEN', $token, [
            'expires' => $this->getCookieExpire(),
            'path' => $path,
            'domain' => $domain,
            'secure' => $secure,
            'httponly' => false, // 允许 JavaScript 访问
            'samesite' => 'Lax', // SameSite 属性
        ]);

        if (!method_exists($response, 'withCookie')) {
            return $response->withHeader('Set-Cookie', (string)$cookie);
        }

        return $response->withCookie($cookie);
    }
}
```

## 错误处理

当 CSRF 验证失败时，会抛出 `TokenMismatchException` 异常：

```php
use Larmias\Http\CSRF\Exceptions\TokenMismatchException;

try {
    // 可能触发 CSRF 验证的代码
} catch (TokenMismatchException $e) {
    // 处理 CSRF 验证失败
}
```
