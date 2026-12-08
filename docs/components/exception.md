# 异常处理组件

`larmias/exception-handler` 提供异常处理器调度、渲染与上报能力，核心是把异常交给一组处理器依次处理。

## 安装与配置

```bash
composer require larmias/exception-handler
```

发布配置为 `config/exceptions.php`：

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

## 异常处理器

继承 `Larmias\ExceptionHandler\ExceptionHandler` 并覆写需要的方法：

```php
use Larmias\ExceptionHandler\ExceptionHandler;
use Throwable;

class CustomExceptionHandler extends ExceptionHandler
{
    // 判断本处理器是否处理该异常，默认返回 true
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

| 方法 | 说明 |
| --- | --- |
| `isValid(Throwable): bool` | 是否处理该异常，默认 `true` |
| `handle(Throwable, mixed $result, mixed $args = null): mixed` | 处理逻辑，默认原样返回 `$result` |
| `stopPropagation(): void` | 停止后续处理器调用 |
| `isPropagationStopped(): bool` | 查询是否已停止传播 |

只有 `isValid()` 返回 `true` 的处理器才会执行 `handle()`；任一处理器调用 `stopPropagation()` 后，后续处理器不再执行。处理器基类不提供日志方法，需要记日志请自行从容器获取日志组件。

## 调度器

```php
use Larmias\ExceptionHandler\Contracts\ExceptionHandlerDispatcherInterface;

/** @var ExceptionHandlerDispatcherInterface $dispatcher */
$dispatcher = $container->get(ExceptionHandlerDispatcherInterface::class);

$result = $dispatcher->dispatch($e, [
    CustomExceptionHandler::class,
    AnotherExceptionHandler::class,
], $args);
```

`dispatch(Throwable $e, array $handlers, mixed $args = null): mixed` 返回最后一个处理器的结果，没有处理器处理时返回 `null`。服务提供者用 `bindIf` 把 `ExceptionHandlerDispatcherInterface` 绑定到 `ExceptionHandlerDispatcher`。

## 注解注册处理器

`#[ExceptionHandler]` 标注在**类**上，可选 `name` 指定配置分组：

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

注解只负责把类名加入对应分组，重复的类名不会重复添加。处理逻辑由 `isValid()` / `handle()` 决定，与方法名无关。

## 异常渲染

`Render` 实现 `RenderInterface::render(Throwable): string`，内置两个渲染器：

- `Larmias\ExceptionHandler\Render\JsonRender`：输出 JSON；
- `Larmias\ExceptionHandler\Render\HtmlRender`：输出 HTML 调试页面。

构造参数为 `ConfigInterface|array|null`，可传 `ignore_vars` 等配置。基类提供 `addDataTableCallback(string $name, callable $callback)` 添加额外数据表。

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

`ReportExceptionHandler` 把异常写入日志，可继承它覆写 `report()` 扩展上报渠道：

```php
use Larmias\ExceptionHandler\ReportExceptionHandler;
use Throwable;

class MyReportHandler extends ReportExceptionHandler
{
    public function report(Throwable $e): void
    {
        // 自定义上报（邮件、Sentry 等）
        parent::report($e);
    }
}
```

- 构造函数接收可选 `LoggerInterface`；`handle()` 调用 `report()` 后原样返回 `$result`，不改变响应；
- `$dontReport` 数组列出的异常类（含子类）会被跳过；
- 日志级别取 `$levels[异常类名]`，缺省 `error`；上报失败不影响业务。

## 处理器示例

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
        // HttpException 提供 getStatusCode() 与 getHeaders()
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

### 停止传播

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
