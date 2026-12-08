# 事件

Larmias 的事件系统基于 PSR-14（`psr/event-dispatcher`）实现，由 `EventDispatcher`、`ListenerProvider` 与 `ListenerInterface` 组成，支持事件继承/接口匹配、优先级排序和可停止事件的传播控制。

## 安装与容器绑定

```bash
composer require larmias/event
```

`Application` 构造时会绑定：

| 接口 | 实现/工厂 | 初始内容 |
| --- | --- | --- |
| `Psr\EventDispatcher\ListenerProviderInterface` | `ListenerProviderFactory::make()` | 默认注册 `WorkerStartListener` |
| `Psr\EventDispatcher\EventDispatcherInterface` | `EventDispatcherFactory::make()` | 使用上述 `ListenerProviderInterface` |

`EventServiceProvider` 在 `boot()` 中发布 `config/listeners.php` 模板（默认内容为 `return [];`）。

## 核心组件

| 组件 | 说明 |
| --- | --- |
| `Larmias\Event\EventDispatcher` | 实现 PSR-14 `EventDispatcherInterface`，负责调度 |
| `Larmias\Event\ListenerProvider` | 实现 `ListenerProviderInterface`，按事件类型匹配并用 `SplPriorityQueue` 排序 |
| `Larmias\Event\ListenerData` | 单条监听记录：`event`、`listener`、`priority` |
| `Larmias\Event\Contracts\ListenerInterface` | 监听器契约，定义 `listen()` 与 `process()` |
| `Larmias\Event\ListenerProviderFactory` | 从容器与监听器配置构建 `ListenerProvider` |
| `Larmias\Event\EventDispatcherFactory` | 从容器构建 `EventDispatcher` |

## 定义事件

事件是任意对象，无需继承基类。

```php
class UserRegisteredEvent
{
    public function __construct(
        public User $user,
        public \DateTime $registeredAt = new \DateTime()
    ) {}
}
```

### 可停止事件

实现 `Psr\EventDispatcher\StoppableEventInterface` 后，监听器可让调度提前结束。接口只要求实现 `isPropagationStopped()`；如何置位由事件自身决定。

```php
use Psr\EventDispatcher\StoppableEventInterface;

class BeforeUserDeleteEvent implements StoppableEventInterface
{
    public bool $propagationStopped = false;

    public function __construct(
        public User $user,
        public string $reason = ''
    ) {}

    public function isPropagationStopped(): bool
    {
        return $this->propagationStopped;
    }
}

// 监听器中置位
$event->propagationStopped = true;
```

调度器在**每个监听器执行之后**检查 `isPropagationStopped()`：为 `true` 时立即中断后续监听器。

::: warning 预先停止的事件仍会执行第一个监听器
因为检查发生在调用之后，若事件在进入 `dispatch()` 前就已处于停止状态，第一个匹配的监听器依然会被调用，之后才中断。仓库中 `tests/Event/EventTest.php::testPreStoppedEventSkipsAllListeners` 期望跳过全部监听器，当前实现下该用例会失败（实测调用数为 1）。
:::

## 事件监听器

### 监听器类

监听器需实现 `Larmias\Event\Contracts\ListenerInterface`：

```php
use Larmias\Event\Contracts\ListenerInterface;

class UserRegisteredListener implements ListenerInterface
{
    public function __construct(private EmailService $emailService) {}

    // 返回感兴趣的事件类名（类、父类或接口均可）
    public function listen(): array
    {
        return [UserRegisteredEvent::class, UserUpdatedEvent::class];
    }

    // 方法名固定为 process，参数为事件对象
    public function process(object $event): void
    {
        $this->emailService->sendWelcomeEmail($event->user);
    }
}
```

::: warning
监听器方法名是 `listen()` 与 `process(object $event)`，不是 `handle()`。通过工厂注册时，监听器实例由容器解析，构造依赖会自动注入。
:::

### 手动注册

`ListenerProvider::on()` 可直接注册任意 callable，不要求实现 `ListenerInterface`：

```php
use Larmias\Event\ListenerProvider;

$provider = new ListenerProvider();

$provider->on(UserRegisteredEvent::class, [new UserRegisteredListener($emailService), 'process']);

// 指定优先级，默认 1，数值越大越先执行
$provider->on(UserRegisteredEvent::class, function (UserRegisteredEvent $event) {
    echo "用户 {$event->user->getName()} 已注册";
}, 100);
```

- 事件匹配采用 `$event instanceof $listener->event`，因此监听父类或接口可捕获所有子类事件；
- 内部使用 `SplPriorityQueue` 按优先级出队；**相同优先级之间的相对顺序不保证稳定**，不要依赖注册顺序；
- `ListenerProvider` 没有提供注销单个监听器的方法，需要动态增删时请自行管理 `$provider->listeners` 数组。

### 通过工厂批量注册

```php
use Larmias\Event\ListenerProviderFactory;

$provider = ListenerProviderFactory::make($container, [
    UserRegisteredListener::class => 100, // 类名 => 优先级
    OrderCreatedListener::class,          // 数字索引，优先级默认 1
]);
```

`ListenerProviderFactory::register()` 会从容器解析类，仅当实例实现 `ListenerInterface` 时遍历 `listen()` 返回值并调用 `$provider->on($event, [$instance, 'process'], $priority)`。未实现该接口的服务会被**静默忽略**（不抛异常）。

## 事件调度

```php
use Larmias\Event\EventDispatcher;
use Larmias\Event\EventDispatcherFactory;

$dispatcher = new EventDispatcher($provider);
$event = new UserRegisteredEvent(new User('John'));
$result = $dispatcher->dispatch($event); // 返回传入的事件对象本身

$dispatcher = EventDispatcherFactory::make($container);
```

监听器抛出的异常会直接向外传播，`EventDispatcher` 不做捕获；事件对象在调度过程中不会被替换，`dispatch()` 始终返回原对象。

```php
$event = new BeforeUserDeleteEvent($user, '违反用户协议');
$dispatcher->dispatch($event);

if ($event->isPropagationStopped()) {
    echo "用户删除操作已被阻止";
}
```

## 注册到框架

框架启动时由 `BootServiceProvider::boot()` 统一注册监听器，来源有三处：`config/listeners.php`、`ServiceProvider::listener()`（服务发现）与 `#[Listener]` 注解（服务发现）。

### 配置文件方式

`config/listeners.php` 的格式是**监听器类名到优先级的映射**，不是事件到监听器列表：

```php
// config/listeners.php
return [
    UserRegisteredListener::class => 100,  // 指定优先级
    OrderCreatedListener::class,           // 数字索引，优先级默认 1
];
```

事件类型由各监听器的 `listen()` 方法决定，`BootServiceProvider` 合并配置与服务发现结果后，通过 `ListenerProviderFactory::register()` 注册到 `ListenerProviderInterface` 实例。

### 通过服务提供者注册

```php
use Larmias\Framework\ServiceProvider;

class EventServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->listener([
            UserRegisteredListener::class,
            OrderCreatedListener::class => 50,
        ]);
    }
}
```

`listener()` 底层调用 `ServiceDiscover::listener()`，把监听器登记到服务发现配置；发现结果写入 `runtime/services.php`，与 `config/listeners.php` 合并。详见[服务提供者 · listener()](./provider.md#listener)。

### 通过注解注册

`#[Listener]` 标记的类会被服务发现自动收集到监听器列表。注解本身无参数，事件类型仍由 `listen()` 决定。

```php
use Larmias\Event\Annotation\Listener;
use Larmias\Event\Contracts\ListenerInterface;

#[Listener]
class UserRegisteredListener implements ListenerInterface
{
    public function listen(): array
    {
        return [UserRegisteredEvent::class];
    }

    public function process(object $event): void
    {
        // 处理事件
    }
}
```

修改注解后若 `runtime/services.php` 未更新，需要清理 runtime 缓存重新发现。详见[注解 · @Listener](./annotation.md#listener)。

## 框架内置事件

运行容器在生命周期中派发以下 PSR-14 事件（位于 `Larmias\Engine\Events`）：

| 事件 | 携带数据 | 派发时机 |
| --- | --- | --- |
| `BeforeStart` | `KernelInterface $kernel` | `Kernel::run()` 中，驱动启动前 |
| `WorkerStart` | `int $workerId` | worker 启动回调之前 |
| `AfterWorkerStart` | `int $workerId` | worker 启动回调之后 |
| `WorkerStop` | `int $workerId` | worker 停止回调之前 |

框架默认注册的 `WorkerStartListener` 监听 `WorkerStart`，其 `process()` 调用 `$app->initialize()`——也就是说**应用配置的加载、服务提供者的注册与启动实际发生在 worker 启动事件之后**。详见[运行容器 · 事件与回调](./engine.md#事件与回调)。

## 在控制器中使用

```php
use Psr\EventDispatcher\EventDispatcherInterface;

class UserController
{
    public function __construct(
        private EventDispatcherInterface $eventDispatcher,
        private UserRepository $userRepository
    ) {}

    public function register(Request $request): Response
    {
        $user = new User($request->get('name'), $request->get('email'));
        $this->userRepository->save($user);

        $this->eventDispatcher->dispatch(new UserRegisteredEvent($user));

        return response()->json(['message' => '注册成功']);
    }
}
```

## API 速查

| 方法 | 说明 |
| --- | --- |
| `ListenerProvider::on(string $event, callable $listener, int $priority = 1): void` | 注册监听器 |
| `ListenerProvider::getListenersForEvent(object $event): iterable` | 按 `instanceof` 与优先级返回监听器 |
| `EventDispatcher::dispatch(object $event): object` | 调度并返回原事件对象 |
| `ListenerProviderFactory::make(ContainerInterface $container, array $listeners = []): ListenerProviderInterface` | 批量构建 provider |
| `ListenerProviderFactory::register(ListenerProviderInterface $provider, ContainerInterface $container, string $listener, int $priority = 1): void` | 注册单个监听器类 |
| `EventDispatcherFactory::make(ContainerInterface $container): EventDispatcherInterface` | 从容器构建 dispatcher |
| `ListenerInterface::listen(): array` / `process(object $event): void` | 监听器契约 |
