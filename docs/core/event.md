# 事件

Larmias 的事件系统基于 PSR-14（`psr/event-dispatcher`）实现，由 `EventDispatcher`、`ListenerProvider` 与 `ListenerInterface` 组成，支持事件继承/接口匹配、优先级排序和事件传播控制。

## 核心组件

| 组件 | 说明 |
| --- | --- |
| `Larmias\Event\EventDispatcher` | 实现 `Psr\EventDispatcher\EventDispatcherInterface`，负责调度 |
| `Larmias\Event\ListenerProvider` | 实现 `ListenerProviderInterface`，按事件类型收集监听器并排序 |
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

调度器在每个监听器执行后检查：若事件实现了该接口且 `isPropagationStopped()` 为 `true`，立即中断后续监听器。事件调度前已处于停止状态时，所有监听器都会被跳过。

## 事件监听器

### 创建监听器类

监听器需实现 `Larmias\Event\Contracts\ListenerInterface`：

```php
use Larmias\Event\Contracts\ListenerInterface;

class UserRegisteredListener implements ListenerInterface
{
    public function __construct(private EmailService $emailService) {}

    // 返回感兴趣的事件类，可为类、父类或接口
    public function listen(): array
    {
        return [UserRegisteredEvent::class];
    }

    // 方法名固定为 process，参数为事件对象
    public function process(object $event): void
    {
        $this->emailService->sendWelcomeEmail($event->user);
    }
}
```

一个监听器可监听多个事件：

```php
public function listen(): array
{
    return [
        UserRegisteredEvent::class,
        UserUpdatedEvent::class,
    ];
}
```

::: warning
监听器方法名是 `listen()` 与 `process(object $event)`，不是 `handle()`。容器会解析监听器类的构造依赖。
:::

### 手动注册监听器

通过 `ListenerProvider::on()` 直接注册任意 callable（不要求实现 `ListenerInterface`）：

```php
use Larmias\Event\ListenerProvider;

$provider = new ListenerProvider();

// 注册监听器
$provider->on(UserRegisteredEvent::class, [new UserRegisteredListener($emailService), 'process']);

// 指定优先级（默认 1，数值越大越先执行）
$provider->on(UserRegisteredEvent::class, function (UserRegisteredEvent $event) {
    echo "用户 {$event->user->getName()} 已注册";
}, 100);
```

`ListenerProvider` 使用 `SplPriorityQueue` 按优先级排序。事件匹配采用 `instanceof`，因此监听父类或接口可捕获所有子类事件。

## 事件调度

```php
use Larmias\Event\EventDispatcher;

$dispatcher = new EventDispatcher($provider);

$event = new UserRegisteredEvent(new User('John'));
$result = $dispatcher->dispatch($event);  // 返回传入的事件对象本身
```

配合可停止事件：

```php
$event = new BeforeUserDeleteEvent($user, '违反用户协议');
$dispatcher->dispatch($event);

if ($event->isPropagationStopped()) {
    echo "用户删除操作已被阻止";
}
```

## 监听器优先级

```php
// 高优先级（先执行）
$provider->on(UserRegisteredEvent::class, function ($event) {
    echo "高优先级";
}, 100);

// 默认优先级 1
$provider->on(UserRegisteredEvent::class, function ($event) {
    echo "普通";
});

// 低优先级（后执行）
$provider->on(UserRegisteredEvent::class, function ($event) {
    echo "低优先级";
}, -10);
```

## 注册到框架

框架启动时会由 `BootServiceProvider` 统一注册监听器，来源有两处：`config/listeners.php` 配置和服务发现（`ServiceDiscover`）。

### 配置文件方式

`config/listeners.php` 的格式是**监听器类名到优先级的映射**（不是事件到监听器列表）：

```php
// config/listeners.php
return [
    UserRegisteredListener::class => 100,  // 指定优先级
    OrderCreatedListener::class,           // 数字索引，优先级默认 1
];
```

事件类型由各监听器的 `listen()` 方法返回，`BootServiceProvider` 通过 `ListenerProviderFactory::register()` 完成注册：从容器取出监听器实例，遍历其 `listen()` 返回的事件类，调用 `$provider->on($event, [$instance, 'process'], $priority)`。

### 通过服务提供者注册

```php
use Larmias\Framework\ServiceProvider;

class EventServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->listener([
            UserRegisteredListener::class,
            OrderCreatedListener::class => 50,  // 支持带优先级
        ]);
    }
}
```

`listener()` 底层调用 `ServiceDiscover::listener()`，把监听器登记到服务发现配置中，最终与 `config/listeners.php` 合并。

### @Listener 注解

`#[Listener]` 注解标记的类会被服务发现自动收集到监听器列表。注解本身无参数，事件类型仍由 `listen()` 决定。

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
