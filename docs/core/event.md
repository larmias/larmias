# 事件

Larmias 提供了一个完整的事件系统，基于 PSR-14 事件调度器标准实现，支持事件监听、优先级排序和事件传播控制。

## 定义事件

### 创建事件类

```php
class UserRegisteredEvent
{
    public function __construct(
        public User $user,
        public DateTime $registeredAt = new DateTime()
    ) {}
}

class OrderCreatedEvent
{
    public function __construct(
        public Order $order,
        public User $user
    ) {}
}
```

### 可停止事件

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

    public function stopPropagation(): void
    {
        $this->propagationStopped = true;
    }
}
```

## 事件监听器

### 创建监听器类

```php
class UserRegisteredListener
{
    public function __construct(
        private EmailService $emailService,
        private LoggerInterface $logger
    ) {}

    public function handle(UserRegisteredEvent $event): void
    {
        // 发送欢迎邮件
        $this->emailService->sendWelcomeEmail($event->user);

        // 记录日志
        $this->logger->info('用户注册', [
            'user_id' => $event->user->getId(),
            'email' => $event->user->getEmail(),
            'registered_at' => $event->registeredAt->format('Y-m-d H:i:s'),
        ]);
    }
}

class OrderCreatedListener
{
    public function __construct(
        private NotificationService $notificationService,
        private InventoryService $inventoryService
    ) {}

    public function handle(OrderCreatedEvent $event): void
    {
        // 发送订单通知
        $this->notificationService->sendOrderConfirmation($event->user, $event->order);

        // 更新库存
        $this->inventoryService->decreaseStock($event->order->getItems());
    }
}
```

### 注册监听器

```php
// 注册监听器
$listenerProvider->on(UserRegisteredEvent::class, [new UserRegisteredListener(), 'handle']);

// 注册带优先级的监听器
$listenerProvider->on(
    OrderCreatedEvent::class,
    [new OrderCreatedListener(), 'handle'],
    100 // 优先级，数值越大优先级越高
);

// 使用闭包注册监听器
$listenerProvider->on(UserRegisteredEvent::class, function (UserRegisteredEvent $event) {
    echo "用户 {$event->user->getName()} 已注册";
});
```

## 事件调度

### 调度事件

```php
// 创建并调度事件
$user = new User('John Doe', 'john@example.com');
$event = new UserRegisteredEvent($user);

// 调度事件，所有监听器将被调用
$eventDispatcher->dispatch($event);

// 调度订单创建事件
$order = new Order(/* ... */);
$event = new OrderCreatedEvent($order, $user);
$eventDispatcher->dispatch($event);
```

### 处理可停止事件

```php
// 调度可停止事件
$event = new BeforeUserDeleteEvent($user, '违反用户协议');

// 监听器可以决定是否停止事件传播
$eventDispatcher->dispatch($event);

if ($event->isPropagationStopped()) {
    echo "用户删除操作已被阻止";
} else {
    // 继续删除用户
    $userRepository->delete($user);
}
```

## 事件监听器优先级

### 设置监听器优先级

```php
// 高优先级监听器（先执行）
$listenerProvider->on(UserRegisteredEvent::class, function ($event) {
    echo "高优先级监听器";
}, 100);

// 中等优先级监听器
$listenerProvider->on(UserRegisteredEvent::class, function ($event) {
    echo "中等优先级监听器";
}, 50);

// 低优先级监听器（后执行）
$listenerProvider->on(UserRegisteredEvent::class, function ($event) {
    echo "低优先级监听器";
}, 10);
```

## 事件注解

### @Listener 注解

使用 `@Listener` 注解自动注册事件监听器。

```php
use Larmias\Event\Annotation\Listener;

class UserRegisteredEvent
{
    public function __construct(public User $user) {}
}

#[Listener]
class UserRegisteredListener
{
    public function __construct(private EmailService $emailService) {}

    public function handle(UserRegisteredEvent $event): void
    {
        $this->emailService->sendWelcomeEmail($event->user);
    }
}

// 监听器类名与事件类名匹配时，可以省略事件类型
#[Listener]
class UserRegisteredHandler
{
    public function handle(UserRegisteredEvent $event): void
    {
        // 处理用户注册事件
    }
}
```

## 事件监听器配置

### 配置文件方式

```php
// config/listeners.php

return [
    // 事件 => 监听器列表
    UserRegisteredEvent::class => [
        [UserRegisteredListener::class, 'handle'],
        [UserActivityListener::class, 'logRegistration'],
        [PromotionListener::class, 'applyWelcomeBonus'],
    ],

    OrderCreatedEvent::class => [
        [OrderCreatedListener::class, 'handle'],
        [AnalyticsListener::class, 'trackOrder'],
    ],
];
```

### 在控制器中使用事件

```php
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

        // 调度事件
        $this->eventDispatcher->dispatch(new UserRegisteredEvent($user));

        return response()->json(['message' => '注册成功']);
    }
}
```
