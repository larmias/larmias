# 中间件

Larmias 提供了强大的中间件系统，用于处理 HTTP 请求和响应。中间件可以用于认证、日志记录、CORS 处理等多种场景。

## 基本中间件

### 创建中间件

```php
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class ExampleMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // 请求处理前的逻辑
        echo "请求处理前\n";

        // 调用下一个中间件或处理器
        $response = $handler->handle($request);

        // 响应处理后的逻辑
        echo "请求处理后\n";

        return $response;
    }
}
```

## 中间件注解

### @Middleware 注解

使用 `@Middleware` 注解为控制器或方法添加中间件。

```php
use Larmias\HttpServer\Annotation\Middleware;
use Larmias\HttpServer\Annotation\Controller;

#[Controller]
class UserController
{
    // 为整个控制器添加中间件
    #[Middleware(AuthMiddleware::class)]
    #[Middleware(CorsMiddleware::class)]
    public function profile()
    {
        return ['user' => 'profile'];
    }

    // 为特定方法添加中间件
    #[Middleware(AdminMiddleware::class)]
    public function adminOnly()
    {
        return ['admin' => 'data'];
    }

    // 多个中间件
    #[Middleware(AuthMiddleware::class, CorsMiddleware::class)]
    public function complexAction()
    {
        return ['data' => 'complex'];
    }
}
```

### @PriorityMiddleware 注解

使用 `@PriorityMiddleware` 注解为中间件设置优先级。

```php
use Larmias\HttpServer\Annotation\PriorityMiddleware;
use Larmias\Contracts\CoreMiddlewareInterface;

#[Controller]
class UserController
{
    // 高优先级中间件（先执行）
    #[PriorityMiddleware(LoggingMiddleware::class, 100)]
    // 中等优先级中间件
    #[PriorityMiddleware(AuthMiddleware::class, 50)]
    // 低优先级中间件（后执行）
    #[PriorityMiddleware(CorsMiddleware::class, 10)]
    public function profile()
    {
        return ['user' => 'profile'];
    }

    // 使用默认优先级
    #[PriorityMiddleware(DefaultMiddleware::class)]
    public function default()
    {
        return ['data' => 'default'];
    }
}
```

## 常用中间件示例

### CORS 中间件

```php
class CorsMiddleware implements MiddlewareInterface
{
    public function __construct(private array $config = []) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // 处理预检请求
        if ($request->getMethod() === 'OPTIONS') {
            return $this->createCorsResponse();
        }

        // 处理实际请求
        $response = $handler->handle($request);

        // 添加 CORS 头
        return $this->addCorsHeaders($response);
    }

    private function createCorsResponse(): ResponseInterface
    {
        $response = new Response();
        return $this->addCorsHeaders($response);
    }

    private function addCorsHeaders(ResponseInterface $response): ResponseInterface
    {
        $config = array_merge([
            'allow_origin' => '*',
            'allow_methods' => 'GET, POST, PUT, DELETE, OPTIONS',
            'allow_headers' => 'Content-Type, Authorization',
            'max_age' => 86400,
        ], $this->config);

        return $response
            ->withHeader('Access-Control-Allow-Origin', $config['allow_origin'])
            ->withHeader('Access-Control-Allow-Methods', $config['allow_methods'])
            ->withHeader('Access-Control-Allow-Headers', $config['allow_headers'])
            ->withHeader('Access-Control-Max-Age', (string)$config['max_age']);
    }
}
```

## 中间件配置

### 全局中间件配置

```php
// config/middleware.php

return [
    // 全局中间件
    'global' => [
        CorsMiddleware::class,
        LoggingMiddleware::class,
    ],

    // 路由中间件
    'route' => [
        'auth' => [AuthMiddleware::class],
        'admin' => [AuthMiddleware::class, AdminMiddleware::class],
        'api' => [AuthMiddleware::class, RateLimitMiddleware::class],
    ],
];
```

### 中间件参数配置

```php
// config/middleware.php

return [
    'parameters' => [
        CorsMiddleware::class => [
            'allow_origin' => 'https://example.com',
            'allow_methods' => 'GET, POST, PUT, DELETE',
            'allow_headers' => 'Content-Type, Authorization',
        ],
        RateLimitMiddleware::class => [
            'requests' => 60,
            'window' => 60,
        ],
        CompressionMiddleware::class => [
            'minLength' => 2048,
            'allowedTypes' => ['text/html', 'text/css', 'application/javascript', 'application/json'],
        ],
    ],
];
```
