# 异常处理组件

`larmias/exception-handler` 提供异常处理器调度、渲染与上报能力。核心是 `ExceptionHandlerDispatcher`：把异常依次交给一组处理器，直到某个处理器停止传播。

## 安装与配置

```bash
composer require larmias/exception-handler
```

发布配置为 `config/exceptions.php`（`ExceptionHandlerServiceProvider::boot()` 中注册发布）：

```php
return [
    'handler' => [
        'http' => [
            // 该分组下的异常处理器类名
            App\Exceptions\CustomExceptionHandler::class,
        ],
    ],
    'ignore_vars' => [
        // 渲染异常时不显示的变量名（如 password、token）
    ],
];
```

`handler.http` 是 HTTP 场景默认使用的一组处理器；也可按分组名自定义（见下方注解）。

## 核心概念

### 异常处理器

继承 `Larmias\ExceptionHandler\ExceptionHandler` 并覆写两个方法：

```php
use Larmias\ExceptionHandler\ExceptionHandler;
use Throwable;

class CustomExceptionHandler extends ExceptionHandler
{
    // 判断本处理器是否处理该异常
    public function isValid(Throwable $e): bool
    {
        return $e instanceof \RuntimeException;
    }

    // 处理异常；$result 是上一个处理器的返回值，$args 为附加参数
    public function handle(Throwable $e, mixed $result, mixed $args = null): mixed
    {
        return ['error' => $e->getMessage()];
    }
}
```

基类还提供传播控制：

| 方法 | 说明 |
|---|---|
| `stopPropagation(): void` | 停止后续处理器调用 |
| `isPropagationStopped(): bool` | 查询是否已停止传播 |

处理器基类**没有** `logException()` 等日志方法——需要记日志请自行从容器获取日志组件。

### 调度器

```php
use Larmias\ExceptionHandler\Contracts\ExceptionHandlerDispatcherInterface;

/** @var ExceptionHandlerDispatcherInterface $dispatcher */
$dispatcher = $container->get(ExceptionHandlerDispatcherInterface::class);

$result = $dispatcher->dispatch($e, [
    CustomExceptionHandler::class,
    AnotherExceptionHandler::class,
], $args);
```

`dispatch(Throwable $e, array $handlers, mixed $args = null): mixed` 依次实例化并调用每个处理器：只有 `isValid()` 返回 true 的处理器才执行 `handle()`；任一处理器调用 `stopPropagation()` 后立即停止。服务提供者用 `bindIf` 把 `ExceptionHandlerDispatcherInterface` 绑定到 `ExceptionHandlerDispatcher`。

## 注解注册处理器

`#[ExceptionHandler]` 标注在**类**上，可选 `name` 参数指定配置分组：

```php
use Larmias\ExceptionHandler\Annotation\ExceptionHandler;

#[ExceptionHandler]              // 注册到 exceptions.handler
class GlobalHandler extends \Larmias\ExceptionHandler\ExceptionHandler
{
}

#[ExceptionHandler(name: 'http')] // 注册到 exceptions.handler.http
class HttpHandler extends \Larmias\ExceptionHandler\ExceptionHandler
{
}
```

`ExceptionHandlerAnnotationHandler::collect()` 会把类名 `push` 到对应配置键（已存在则不重复添加）。注解本身**不关心类里的方法名**，也不需要按 `handleXxx` 命名——异常处理逻辑由 `isValid()` / `handle()` 决定。

## 异常渲染

`Render` 是抽象类，实现 `RenderInterface`（`render(Throwable): string`）。内置两个具体渲染器：

- `Larmias\ExceptionHandler\Render\JsonRender`
- `Larmias\ExceptionHandler\Render\HtmlRender`

构造参数为 `ConfigInterface|array|null`，可传 `ignore_vars` 等配置。基类提供 `addDataTableCallback(string $name, callable $callback)` 添加额外数据表，以及 `getDataOfTable()`、`getData(Throwable $e)` 收集异常信息。

自定义渲染器继承 `Render` 并实现 `render()`：

```php
use Larmias\ExceptionHandler\Render\Render;
use Throwable;

class CustomRender extends Render
{
    public function render(Throwable $e): string
    {
        $data = [
            'message' => $e->getMessage(),
            'code' => $e->getCode(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ];
        return json_encode($data, JSON_UNESCAPED_UNICODE);
    }
}
```

## 异常上报

`ReportExceptionHandler` 是一个把异常写入日志的处理器：

```php
use Larmias\ExceptionHandler\ReportExceptionHandler;

class MyReportHandler extends ReportExceptionHandler
{
    // report() 是 public，可在子类覆写以扩展上报渠道
    public function report(Throwable $e): void
    {
        // 自定义上报（邮件、Sentry 等）
        parent::report($e);
    }
}
```

要点：

- 构造函数接收可选 `LoggerInterface`；`handle()` 调用 `report()` 后原样返回 `$result`（不改变响应）；
- `report()` 内部先经 `isDontReport()` 判断——`$dontReport` 数组里列出的异常类（含子类）会被跳过；
- 上报级别取 `$levels[异常类名]`，缺省 `error`，通过 `$logger->log()` 写出；整个过程被 `try/catch` 包裹，上报失败不影响业务。

## 常见处理器示例

### HTTP 异常

```php
use Larmias\ExceptionHandler\ExceptionHandler;
use Larmias\HttpServer\Exceptions\HttpException;
use Throwable;

class HttpExceptionHandler extends ExceptionHandler
{
    public function isValid(Throwable $e): bool
    {
        return $e instanceof HttpException;
    }

    public function handle(Throwable $e, mixed $result, mixed $args = null): mixed
    {
        // HttpException 提供 getStatusCode()
        return ['status' => $e->getStatusCode(), 'message' => $e->getMessage()];
    }
}
```

### 验证异常

```php
use Larmias\ExceptionHandler\ExceptionHandler;
use Larmias\Validation\Exceptions\RuleException;
use Throwable;

class ValidationExceptionHandler extends ExceptionHandler
{
    public function isValid(Throwable $e): bool
    {
        return $e instanceof RuleException;
    }

    public function handle(Throwable $e, mixed $result, mixed $args = null): mixed
    {
        // RuleException 提供 getRule()，没有 getErrors()
        return ['message' => $e->getMessage(), 'rule' => $e->getRule()];
    }
}
```

::: warning
验证组件抛出的异常是 `Larmias\Validation\Exceptions\RuleException`（继承 `RuntimeException`），提供 `getRule()` 方法，不存在 `ValidationException::getErrors()`。
:::

## 传播控制示例

```php
class FirstHandler extends ExceptionHandler
{
    public function isValid(Throwable $e): bool
    {
        return true;
    }

    public function handle(Throwable $e, mixed $result, mixed $args = null): mixed
    {
        $this->stopPropagation();   // 后续处理器不再执行
        return 'handled by first';
    }
}
```

处理器之间天然构成责任链：每个处理器的 `$result` 入参是链路当前累积的结果，可基于它做二次处理或直接返回新值。
