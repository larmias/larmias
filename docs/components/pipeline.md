# 管道（Pipeline）

`larmias/pipeline` 提供经典的「洋葱模型」管道执行器：把一组可调用单元（`pipes`）依次套娃执行，最终汇入一个目标闭包。中间件系统、请求处理链等场景都基于它。

## 安装

```bash
composer require larmias/pipeline
```

框架环境下 `PipelineServiceProvider` 会自动把 `Larmias\Contracts\PipelineInterface` 绑定到 `Larmias\Pipeline\Pipeline`（用 `bindIf`，不覆盖已有绑定），可直接从容器解析：

```php
use Larmias\Contracts\PipelineInterface;

/** @var PipelineInterface $pipeline */
$pipeline = app(PipelineInterface::class);
```

## 基本用法

```php
use Larmias\Pipeline\Pipeline;

$result = (new Pipeline())
    ->send('initial')                       // 初始数据
    ->through([                             // 管道单元（可调用对象）
        function ($passable, $next) {
            return $next($passable . '|step1');
        },
        function ($passable, $next) {
            return $next($passable . '|step2');
        },
    ])
    ->then(function ($passable) {           // 终点
        return $passable . '|final';
    });

// 'initial|step1|step2|final'
```

每个 pipe 是一个签名为 `function ($passable, $next)` 的可调用对象：

- `$passable` 是当前传递的数据；
- `$next` 是继续向下执行的闭包——**必须显式调用 `$next(...)` 才会进入下一层**，否则链路在此中断；
- 可以在 `$next()` 前后分别写「进入」和「返回」逻辑，形成洋葱结构。

## API

| 方法 | 说明 |
|---|---|
| `send(mixed $passable): self` | 设置初始数据 |
| `through(array $pipes): self` | 设置管道单元数组 |
| `then(Closure $destination): mixed` | 执行管道，返回最终结果 |
| `whenException(callable $handler): self` | 设置异常处理回调 |

`Pipeline` 实现 `Larmias\Contracts\PipelineInterface`（`send` / `through` / `then`）；`whenException` 是实现类额外提供的便捷方法。

## 异常处理

管道单元或终点闭包抛出的 `Throwable` 会被统一捕获，交给 `whenException()` 注册的处理器：

```php
$result = (new Pipeline())
    ->send($request)
    ->through([$middleware1, $middleware2])
    ->whenException(function ($passable, Throwable $e) {
        return ['error' => $e->getMessage()];
    })
    ->then($destination);
```

处理器接收两个参数：`$passable`（抛出点当前的数据）和 `$e`（异常），其返回值作为整个管道的最终结果。

::: tip
如果没有调用 `whenException()` 设置处理器，异常会被**原样重新抛出**（`throw $e`），不做吞没。
:::

## 执行顺序

内部用 `array_reduce(array_reverse($pipes), ...)` 从后往前包裹闭包，因此：

- **进入顺序**：`send()` → pipe1 → pipe2 → … → `then()` 的终点闭包
- **返回顺序**：终点闭包 → … → pipe2 → pipe1 → 调用方

即 pipe1 的 `$next()` 之前的代码最先执行，`$next()` 之后的代码最后执行。

## 注意事项

- `through()` 里的元素必须是**可直接调用的值**（闭包、实现了 `__invoke()` 的对象等）——内部是直接 `return $pipe($passable, $stack)`，不像 Laravel 那样支持 `'Class@method'` 字符串或容器自动解析；
- 若需要按类名解析中间件，请先自行从容器取出实例再放入数组；
- `send()` / `through()` 返回的是同一个 `Pipeline` 实例（可变对象），可连续链式调用，但不要并发复用同一个实例处理不同数据。
