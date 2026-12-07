# 异常处理组件

异常处理组件提供了灵活的异常处理机制，支持自定义异常处理器、异常渲染、异常报告等功能。

## 安装与配置

### 安装

```bash
composer require larmias/exception-handler
```

### 配置

在配置文件中设置异常处理：

```php
// config/exceptions.php
return [
    // 异常处理器
    'handler' => [
        'http' => [
        // 自定义异常处理器
            App\Exceptions\CustomExceptionHandler::class,
            App\Exceptions\ValidationExceptionHandler::class,
        ],
    ],
    // 忽略的变量（用于异常报告）
    'ignore_vars' => [
        'password',
        'token',
        'secret',
    ],
];
```

## 基本使用

### 异常处理器调度

```php
use Larmias\ExceptionHandler\ExceptionHandlerDispatcher;

$dispatcher = $container->get(ExceptionHandlerDispatcher::class);

try {
    // 可能抛出异常的代码
    $result = someOperation();
} catch (Throwable $e) {
    // 调度异常处理器
    $result = $dispatcher->dispatch($e, [
        App\Exceptions\CustomExceptionHandler::class,
        App\Exceptions\AnotherExceptionHandler::class,
    ]);
}
```

### 创建自定义异常处理器

```php
use Larmias\ExceptionHandler\ExceptionHandler;
use Larmias\Contracts\ExceptionHandlerInterface;
use Throwable;

class CustomExceptionHandler extends ExceptionHandler
{
    /**
     * 处理异常
     */
    public function handle(Throwable $e, mixed $result, mixed $args = null): mixed
    {
        // 记录异常日志
        $this->logException($e);
        
        // 返回响应
        return response()->json([
            'error' => $e->getMessage(),
            'code' => $e->getCode(),
        ], 500);
    }
    
    /**
     * 检查是否可以处理此异常
     */
    public function isValid(Throwable $e): bool
    {
        // 只处理特定类型的异常
        return $e instanceof \RuntimeException;
    }
    
    /**
     * 记录异常日志
     */
    protected function logException(Throwable $e): void
    {
        logger()->error($e->getMessage(), [
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => $e->getTraceAsString(),
        ]);
    }
}
```

### 自定义渲染器

```php
use Larmias\ExceptionHandler\Render\Render;
use Larmias\ExceptionHandler\Contracts\RenderInterface;
use Throwable;

class CustomRender extends Render implements RenderInterface
{
    /**
     * 渲染异常
     */
    public function render(Throwable $e): string
    {
        $data = [
            'success' => false,
            'error' => [
                'message' => $e->getMessage(),
                'code' => $e->getCode(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ],
        ];
        
        return json_encode($data, JSON_UNESCAPED_UNICODE);
    }
}
```

## 异常报告

### 报告异常处理器

```php
use Larmias\ExceptionHandler\ReportExceptionHandler;

class MyReportExceptionHandler extends ReportExceptionHandler
{
    /**
     * 报告异常
     */
    protected function report(Throwable $e): void
    {
        // 发送邮件通知
        $this->sendEmail($e);
        
        // 发送到错误追踪服务
        $this->sendToSentry($e);
    }
    
    /**
     * 发送邮件
     */
    protected function sendEmail(Throwable $e): void
    {
        $subject = "异常报告: {$e->getMessage()}";
        $body = $this->formatException($e);
        
        mail('admin@example.com', $subject, $body);
    }
    
    /**
     * 发送到 Sentry
     */
    protected function sendToSentry(Throwable $e): void
    {
        // 使用 Sentry SDK 发送异常
        \Sentry\captureException($e);
    }
    
    /**
     * 格式化异常信息
     */
    protected function formatException(Throwable $e): string
    {
        return sprintf(
            "异常信息: %s\n文件: %s\n行号: %d\n堆栈跟踪:\n%s",
            $e->getMessage(),
            $e->getFile(),
            $e->getLine(),
            $e->getTraceAsString()
        );
    }
}
```

## 注解支持

### 使用注解定义异常处理器

```php
use Larmias\ExceptionHandler\Annotation\ExceptionHandler;

#[ExceptionHandler]
class MyExceptionHandler
{
    /**
     * 处理验证异常
     */
    public function handleValidationException(\Larmias\Validation\Exceptions\ValidationException $e): void
    {
        // 处理验证异常
    }
    
    /**
     * 处理数据库异常
     */
    public function handleDatabaseException(\PDOException $e): void
    {
        // 处理数据库异常
    }
}
```

## 异常传播控制

### 停止异常传播

```php
use Larmias\ExceptionHandler\ExceptionHandler;
use Throwable;

class FirstExceptionHandler extends ExceptionHandler
{
    public function handle(Throwable $e, mixed $result, mixed $args = null): mixed
    {
        // 处理异常
        $response = $this->handleException($e);
        
        // 停止异常传播，不再调用后续处理器
        $this->stopPropagation();
        
        return $response;
    }
    
    protected function handleException(Throwable $e): mixed
    {
        // 异常处理逻辑
        return response()->json(['error' => $e->getMessage()], 500);
    }
}
```

### 检查传播状态

```php
class SecondExceptionHandler extends ExceptionHandler
{
    public function handle(Throwable $e, mixed $result, mixed $args = null): mixed
    {
        // 检查是否停止传播
        if ($this->isPropagationStopped()) {
            return $result;
        }
        
        // 处理异常
        return $this->handleException($e);
    }
}
```

## 高级用法

### 条件异常处理

```php
use Larmias\ExceptionHandler\ExceptionHandler;
use Throwable;

class ConditionalExceptionHandler extends ExceptionHandler
{
    public function isValid(Throwable $e): bool
    {
        // 只在特定条件下处理异常
        return $this->shouldHandle($e);
    }
    
    protected function shouldHandle(Throwable $e): bool
    {
        // 只处理生产环境的异常
        if (app()->environment('production')) {
            return true;
        }
        
        // 只处理特定类型的异常
        return $e instanceof \RuntimeException;
    }
}
```

### 异常链处理

```php
use Larmias\ExceptionHandler\ExceptionHandler;
use Throwable;

class ChainExceptionHandler extends ExceptionHandler
{
    public function handle(Throwable $e, mixed $result, mixed $args = null): mixed
    {
        // 处理当前异常
        $this->processException($e);
        
        // 处理前一个异常
        $previous = $e->getPrevious();
        if ($previous) {
            $this->processException($previous);
        }
        
        return $result;
    }
    
    protected function processException(Throwable $e): void
    {
        // 处理异常逻辑
        logger()->error($e->getMessage());
    }
}
```

### 异常重试

```php
use Larmias\ExceptionHandler\ExceptionHandler;
use Throwable;

class RetryExceptionHandler extends ExceptionHandler
{
    protected int $maxRetries = 3;
    
    public function handle(Throwable $e, mixed $result, mixed $args = null): mixed
    {
        if ($this->shouldRetry($e)) {
            $retries = $args['retries'] ?? 0;
            
            if ($retries < $this->maxRetries) {
                // 重试操作
                $args['retries'] = $retries + 1;
                return $this->retryOperation($args);
            }
        }
        
        // 不重试，返回错误响应
        return $this->handleError($e);
    }
    
    protected function shouldRetry(Throwable $e): bool
    {
        // 只重试特定类型的异常
        return $e instanceof \RuntimeException;
    }
    
    protected function retryOperation(array $args): mixed
    {
        // 重试逻辑
        return retryOperation($args);
    }
    
    protected function handleError(Throwable $e): mixed
    {
        // 错误处理逻辑
        return response()->json(['error' => $e->getMessage()], 500);
    }
}
```

## 特定场景处理

### HTTP 异常处理

```php
use Larmias\ExceptionHandler\ExceptionHandler;
use Larmias\Http\Exceptions\HttpException;
use Throwable;

class HttpExceptionHandler extends ExceptionHandler
{
    public function isValid(Throwable $e): bool
    {
        return $e instanceof HttpException;
    }
    
    public function handle(Throwable $e, mixed $result, mixed $args = null): mixed
    {
        $statusCode = $e->getStatusCode();
        $message = $e->getMessage();
        
        return response()->json([
            'error' => $message,
            'status' => $statusCode,
        ], $statusCode);
    }
}
```

### 验证异常处理

```php
use Larmias\ExceptionHandler\ExceptionHandler;
use Larmias\Validation\Exceptions\ValidationException;
use Throwable;

class ValidationExceptionHandler extends ExceptionHandler
{
    public function isValid(Throwable $e): bool
    {
        return $e instanceof ValidationException;
    }
    
    public function handle(Throwable $e, mixed $result, mixed $args = null): mixed
    {
        $errors = $e->getErrors();
        
        return response()->json([
            'error' => '验证失败',
            'errors' => $errors,
        ], 422);
    }
}
```

### 数据库异常处理

```php
use Larmias\ExceptionHandler\ExceptionHandler;
use PDOException;
use Throwable;

class DatabaseExceptionHandler extends ExceptionHandler
{
    public function isValid(Throwable $e): bool
    {
        return $e instanceof PDOException;
    }
    
    public function handle(Throwable $e, mixed $result, mixed $args = null): mixed
    {
        // 记录数据库异常
        logger()->error('Database error: ' . $e->getMessage(), [
            'sql' => $args['sql'] ?? 'N/A',
            'bindings' => $args['bindings'] ?? [],
        ]);
        
        // 返回友好的错误消息
        return response()->json([
            'error' => '数据库操作失败',
        ], 500);
    }
}
```