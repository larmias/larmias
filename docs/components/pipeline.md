# 管道（Pipeline）

`larmias/pipeline` 提供经典的「洋葱模型」管道执行器：把一组可调用单元（`pipes`）依次执行，最终汇入一个目标闭包。中间件系统、请求处理链等场景都基于它。

## 安装与服务注册

```bash
composer require larmias/pipeline
```

框架环境下 `PipelineServiceProvider` 用 `bindIf` 把 `Larmias\Contracts\PipelineInterface` 绑定到 `Larmias\Pipeline\Pipeline`（不覆盖已有绑定），可直接从容器解析：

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

每个 pipe 是签名为 `function ($passable, $next)` 的可调用对象：

- `$passable` 是当前传递的数据；
- `$next` 是继续向下执行的闭包——**必须显式调用 `$next(...)` 才会进入下一层**，否则链路在此中断，后续 pipe 和终点都不会执行；
- 可在 `$next()` 前后分别写「进入」和「返回」逻辑，形成洋葱结构。

## API

`Pipeline` 实现 `Larmias\Contracts\PipelineInterface`，四个方法均在契约中声明：

| 方法 | 说明 |
|---|---|
| `send(mixed $passable): self` | 设置初始数据 |
| `through(array $pipes): self` | 设置管道单元数组 |
| `whenException(callable $handler): self` | 设置异常处理回调 |
| `then(Closure $destination): mixed` | 执行管道，返回最终结果 |

`send()` / `through()` / `whenException()` 都返回同一个 `Pipeline` 实例（可变对象），可链式调用。

## 执行顺序

- **进入顺序**：`send()` → pipe1 → pipe2 → … → `then()` 的终点闭包
- **返回顺序**：终点闭包 → … → pipe2 → pipe1 → 调用方

即 pipe1 中 `$next()` 之前的代码最先执行，`$next()` 之后的代码最后执行。

## 异常处理

管道单元或终点闭包抛出的 `Throwable` 会被捕获，交给 `whenException()` 注册的处理器：

```php
$result = (new Pipeline())
    ->send($request)
    ->through([$middleware1, $middleware2])
    ->whenException(function ($passable, Throwable $e) {
        return ['error' => $e->getMessage()];
    })
    ->then($destination);
```

处理器接收两个参数：`$passable`（抛出点当前的数据）与 `$e`（异常），其返回值作为整个管道的最终结果。未设置处理器时，异常被**原样重新抛出**。

## 注意事项

- `through()` 的元素必须是**可直接调用的值**（闭包、实现了 `__invoke()` 的对象等）；不支持 `'Class@method'` 字符串或容器自动解析，需按类名解析时请先从容器取出实例再放入数组。
- 不要在并发场景下复用同一个 `Pipeline` 实例处理不同数据。
