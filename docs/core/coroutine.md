# 协程

协程组件（`larmias/coroutine`）为上层提供统一的协程与通道抽象，屏蔽 Swoole 与 Workerman/Fiber 两种运行环境的差异。它本身主要由**门面 + 辅助函数 + 同步/并发工具**组成，真正的协程实现由当前[运行容器](./engine.md)的驱动提供（`Swoole\Coroutine` 或 Workerman 的 Fiber 协程）。

## 安装与服务注册

```bash
composer require larmias/coroutine
```

`CoroutineServiceProvider` 在 `register()` 中以 `bindIf()` 绑定：

| 接口 | 默认实现 |
| --- | --- |
| `ConcurrentInterface` | `Concurrent` |
| `ParallelInterface` | `Parallel` |
| `WaitGroupInterface` | `WaitGroup` |
| `WaiterInterface` | `Waiter` |
| `LockerInterface`（`Contracts\Sync`） | `Sync\Locker` |

门面 `Coroutine`、`ChannelFactory`、`Locker` 分别代理 `CoroutineInterface`、`ChannelFactoryInterface`、`LockerInterface`；这些接口的具体实现由引擎驱动的 `Worker::bind()` 在 worker 启动时绑定：

| 接口 | 绑定来源 |
| --- | --- |
| `CoroutineInterface` | `Driver::getCoroutineClass()` |
| `ChannelFactoryInterface` | `Larmias\Engine\Coroutine\ChannelFactory` |
| `TimerInterface`、`ContextInterface`、`EventLoopInterface`、`SignalHandlerInterface` | 对应驱动的 `get*Class()` |

::: tip
`go()`、`channel()` 等函数依赖当前应用上下文已初始化协程实现。在纯 CLI 脚本中直接调用会因容器未绑定对应接口而失败，需在[运行容器](./engine.md#运行时契约绑定)启动的 worker 中使用。
:::

## 门面与辅助函数

### Coroutine 门面

`Larmias\Coroutine\Coroutine` 是 `CoroutineInterface` 的门面，提供以下静态方法：

| 方法 | 说明 |
| --- | --- |
| `create(callable $callable, ...$params): CoroutineCallableInterface` | 创建并启动协程，返回可获取 ID 的句柄 |
| `id(): int` | 当前协程 ID |
| `pid(?int $id = null): int` | 协程所属进程 ID（Workerman 驱动恒为 `0`） |
| `set(array $config): void` | 设置协程配置（Workerman 驱动为空实现） |
| `defer(callable $callable): void` | 注册协程结束时执行的回调 |
| `yield(mixed $value = null): mixed` | 让出当前协程 |
| `resume(int $id, mixed ...$params): mixed` | 恢复指定协程 |
| `isCoroutine(): bool` | 是否处于协程环境 |
| `isFiber(): bool` | 是否处于 Fiber 环境 |
| `isTrueAsync(): bool` | 是否处于引擎原生协程（等价于 `isCoroutine() && ! isFiber()`） |

`create()` 返回的 `CoroutineCallableInterface` 提供 `getId(): int` 与 `execute(callable, ...$params)`。Swoole 实现中 `getId()` 在协程创建失败时抛 `RuntimeException: Coroutine was not be executed.`；Workerman 实现额外提供 `begin()` / `end()` 钩子。

### 辅助函数

组件注册了全局函数（定义在 `Larmias\Coroutine` 命名空间，通常 `use function` 导入）：

| 函数 | 说明 |
| --- | --- |
| `go(callable $callable, mixed ...$params): int` | 创建协程并返回其 ID，可透传参数，等价于 `Coroutine::create($callable, ...$params)->getId()` |
| `defer(callable $callable): void` | 注册协程结束回调 |
| `channel(int $size = 0): ChannelInterface` | 创建通道 |
| `parallel(array $callables, int $concurrent = 0): array` | 并发执行一组任务并收集结果 |
| `wait(Closure $closure, ?float $timeout = null): mixed` | 在协程中执行闭包并同步等待结果 |
| `try_lock(callable $callable, ?string $key = null): mixed` | 加锁执行闭包，自动释放锁 |
| `once(callable $callable, ?string $key = null): bool` | 保证闭包在进程内只执行一次 |

```php
use function Larmias\Coroutine\go;
use function Larmias\Coroutine\defer;

$id = go(function () {
    defer(function () {
        echo "协程结束\n";
    });
    // 协程逻辑
});
```

## 通道（Channel）

通道用于协程间传递数据，是并发安全的有界队列。通过 `ChannelFactory` 门面或 `channel()` 函数创建：

```php
use Larmias\Coroutine\ChannelFactory;
use function Larmias\Coroutine\channel;

$ch1 = ChannelFactory::make(10); // 容量 10
$ch2 = channel();                 // 默认容量 0（驱动内部会至少按 1 处理）
```

`ChannelInterface` API：

| 方法 | 说明 |
| --- | --- |
| `push(mixed $data, float $timeout = -1): bool` | 写入数据，通道满时等待 |
| `pop(float $timeout = -1): mixed` | 读取数据，空时等待；超时返回 `false` |
| `capacity(): int` / `length(): int` | 容量 / 当前元素数 |
| `close(): bool` / `isClosing(): bool` | 关闭 / 是否关闭中 |
| `isEmpty()` / `isFull()` / `isAvailable()` | 状态判断 |
| `hasProducers()` / `hasConsumers()` | 是否有生产者 / 消费者 |
| `isReadable()` / `isWritable()` | **两个驱动都抛 `RuntimeException: Not supported.`** |
| `isTimeout()` | Swoole 可判断最近一次超时；Workerman 驱动抛 `RuntimeException: Not supported.` |

::: warning `pop()` 超时的坑
`pop($timeout)` 超时后返回 `false`，因此不要把 `false` 当作正常的业务数据写入通道后再直接判断。`Waiter` 内部会把结果包装成数组再写入通道，仅用 `false` 判断超时，不再依赖 `isTimeout()`，因此在两个驱动下都能正确区分「超时」与「业务返回 `false`」。
:::

::: warning 容量下限
两个驱动的通道构造都会把容量约束为 `max(1, $size)`，因此 `channel(0)` 实际容量为 `1`，不是无缓冲通道。
:::

## 并发执行

### Parallel

`Parallel` 并发执行多个任务并收集结果，支持限制并发数、按 key 保留结果、聚合异常。

```php
use Larmias\Coroutine\Concurrent\Parallel;

$results = (new Parallel(10))       // 最多 10 个并发
    ->add(fn() => taskA(), 'a')
    ->add(fn() => taskB(), 'b')
    ->wait();
// ['a' => ..., 'b' => ...]
```

使用 `parallel()` 函数更简洁：

```php
use function Larmias\Coroutine\parallel;

$results = parallel([
    'a' => fn() => taskA(),
    'b' => fn() => taskB(),
], concurrent: 5);
```

`wait(bool $throw = true)` 的行为：

- 各任务结果按 `add()` 时的 key（无 key 则用数字索引）写入结果数组；
- 默认 `$throw = true`，任一任务抛异常时，收集所有异常并抛出 `ParallelExecutionException`，可通过 `getResults()` / `getThrowable()`（注意是单数）拿到部分结果与异常；
- 传 `false` 时不抛异常，仅返回成功任务的结果，失败任务的 key 不会出现在结果中；
- `Parallel` 还提供 `count()`（任务数）与 `clear()`（清空任务与结果）。

::: warning 异常访问器命名
`ParallelExecutionException` 的读取方法是 `getThrowable(): array`（单数），写入方法是 `setThrowables()`（复数）；结果读取为 `getResults()`。
:::

### Concurrent

`Concurrent` 用于「只管启动、不收集结果」的场景，通过容量为 `limit` 的通道控制同时在运行的协程数：

```php
use Larmias\Coroutine\Concurrent\Concurrent;

$concurrent = new Concurrent(limit: 5);
foreach ($items as $item) {
    $concurrent->create(function () use ($item) {
        // 处理 $item
    });
}
```

- `create()` 在通道满时会阻塞，直到有协程结束释放槽位；
- 协程内抛出的异常会记录到可选的 `LoggerInterface`（构造第二个参数），不会中断其他任务；
- `limit()` 返回并发上限，`length()` 返回当前运行中数量，`getChannel()` 返回内部通道；
- `limit` 为 `0`（默认值）表示不限并发，此时 `length()` 返回当前运行中的协程数，`getChannel()` 返回一个未被内部使用的占位通道。

## 同步工具

### WaitGroup

用于等待一组协程全部结束：

```php
use Larmias\Coroutine\Sync\WaitGroup;
use function Larmias\Coroutine\go;

$wg = new WaitGroup();
$wg->add(2);

go(function () use ($wg) {
    try {
        // 任务 1
    } finally {
        $wg->done();
    }
});

go(function () use ($wg) {
    try {
        // 任务 2
    } finally {
        $wg->done();
    }
});

$wg->wait(); // 阻塞直到计数归零
```

API：`add(int $delta = 1)`、`done()`、`wait(float $timeout = -1): bool`、`count()`。

- `wait($timeout)` 超时返回 `false`（`pop` 超时），超时后计数会保留，可在 `done()` 后继续复用；
- misuse 会抛异常：`wait()` 期间调用 `add()`、计数为负、重复 `wait()` 都会抛 `BadMethodCallException` / `InvalidArgumentException`；
- `Parallel` 内部正是用 `WaitGroup` 等待所有任务完成。

### Waiter

在协程中执行闭包并同步等待结果，同时把闭包内的异常跨协程抛回调用方：

```php
use Larmias\Coroutine\Sync\Waiter;
use function Larmias\Coroutine\wait;

$value = wait(function () {
    return expensiveCall();
}, timeout: 3.0);
```

`wait(?float $timeout)` 语义：

- 闭包返回值作为结果返回，`false`、`null` 等返回值都会被正确返回；
- 闭包抛出的异常会被包装为 `ExceptionThrower`，在调用方重新抛出原异常；
- 等待超时抛 `WaitTimeoutException`（`Larmias\Contracts\Sync\WaitTimeoutException`），消息形如 `Channel wait failed, reason: Timed out for 3 s`；
- 默认超时由 `Waiter` 构造参数决定（默认 10 秒），可被 `wait()` 的第二参数覆盖。

::: tip 超时后的子协程
超时只会让调用方立即得到 `WaitTimeoutException`，闭包所在的子协程仍会继续执行到结束。若闭包内有长任务，建议自行控制其生命周期。
:::

### Locker 与 try_lock

`Locker`（门面 `Larmias\Coroutine\Locker`，实现 `Sync\Locker`）提供基于通道的协程锁：

```php
use function Larmias\Coroutine\try_lock;
use Larmias\Coroutine\Locker;

try_lock(function () {
    // 临界区
}, 'my-key');

// 或手动加锁/解锁
Locker::lock('my-key');
try {
    // 临界区
} finally {
    Locker::unlock('my-key');
}
```

- `lock(?string $key = null): bool` / `unlock(?string $key = null): bool`，省略 key（或传空字符串）时使用默认键 `larmias_co_lock`；
- 实现内部维护每个 key 的容量为 1 的通道、引用计数与当前持有者协程 id；
- `lock()` 在通道满时会**阻塞等待**，并非「抢不到就返回 false」；同一协程对同一 key 重复加锁会抛 `RuntimeException`（不可重入）；
- `unlock()` 只有当前持有者协程调用才返回 `true`；未持锁、持有者不匹配时返回 `false`，不会误释放其他协程的锁；
- `try_lock()` 的 `RuntimeException('Coroutine lock acquisition failed')` 只在底层通道确实返回失败时触发。

### Once

`Once` 保证闭包在进程内只执行一次（配合 `try_lock`）：

```php
use function Larmias\Coroutine\once;

$executed = once(function () {
    // 初始化逻辑，仅执行一次
}, 'init-key');
// 第一次 true，后续 false
```

未提供 key 时，闭包按定义位置（文件与起始行）生成 key，不同闭包互不影响；字符串、数组方法与可调用对象按其自身标识生成 key。注意这是**进程内**的单例语义，多 worker 进程各自独立。

## 运行环境差异

协程组件是抽象层，实际行为取决于运行模式：

| 能力 | Swoole 驱动 | Workerman 驱动 |
| --- | --- | --- |
| `create()` | `Swoole\Coroutine::create()` | `Workerman\Coroutine::create()` |
| `id()` | `Swoole\Coroutine::getCid()` | 当前 Workerman 协程的 `id()` |
| `pid()` | `getPcid()`；非协程/已销毁时抛 `RuntimeException` | 恒为 `0` |
| `set()` | `Swoole\Coroutine::set()` | 空实现 |
| `defer()` | `Swoole\Coroutine::defer()` | `Workerman\Coroutine::defer()` |
| `yield()` / `resume()` | 底层调用不传递 `$value` / `$params`，传入值会被忽略 | `suspend($value)` / `$co->resume(...$params)` |
| `isCoroutine()` | `id() > 0` | `Workerman\Coroutine::isCoroutine()` |
| `isFiber()` | 恒为 `false` | `Fiber::getCurrent() !== null`（处于 Fiber 中为 `true`） |
| `isTrueAsync()` | `isCoroutine() && ! isFiber()`（协程内为 `true`） | `isCoroutine() && ! isFiber()`（Fiber 协程下恒为 `false`） |
| 通道实现 | `Swoole\Coroutine\Channel` | `Workerman\Coroutine\Channel` |
| `isTimeout()` | 可用 | 抛 `RuntimeException: Not supported.` |

两种模式下的服务发现、任务调度等流程会在启动阶段通过 `run()` 辅助函数进入 `MODE_WORKER` 运行模式（详见[运行容器 · 运行模式](./engine.md#运行模式)），这也是大多数协程工具能正常工作的前提。

## API 速查

| 门面/类 | 方法 |
| --- | --- |
| `Coroutine` | `create`、`id`、`pid`、`set`、`defer`、`yield`、`resume`、`isCoroutine`、`isFiber`、`isTrueAsync` |
| `ChannelFactory` | `make(int $size = 0): ChannelInterface` |
| `Locker` | `lock(?string $key = null): bool`、`unlock(?string $key = null): bool` |
| `ChannelInterface` | `push`、`pop`、`capacity`、`length`、`close`、`isClosing`、`isEmpty`、`isFull`、`isAvailable`、`hasProducers`、`hasConsumers`、`isReadable`、`isWritable`、`isTimeout` |
| `Parallel` | `add`、`wait`、`count`、`clear` |
| `Concurrent` | `create`、`limit`、`length`、`getChannel` |
| `WaitGroup` | `add`、`done`、`wait`、`count` |
| `Waiter` | `wait(Closure $closure, ?float $timeout = null): mixed` |
| `Once` | `do(callable $callable, ?string $key = null): bool` |
