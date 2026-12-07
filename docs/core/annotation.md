# 注解

Larmias 提供了一套强大的注解系统，用于简化代码配置和实现面向切面编程（AOP）。

## 基本注解

### @Inject

属性注入注解，用于自动注入依赖。

```php
use Larmias\Di\Annotation\Inject;

class UserController
{
    #[Inject]
    private UserService $userService;

    #[Inject('custom.service')]
    private ServiceInterface $customService;

    #[Inject(args: ['param1', 'param2'])]
    private Service $serviceWithArgs;

    #[Inject(required: false)]
    private ?OptionalService $optionalService;
}
```

### @Scope

作用域注解，用于定义类的实例化作用域。

```php
use Larmias\Di\Annotation\Scope;

// 单例模式（每次从容器获取都是同一个实例）
#[Scope(Scope::SINGLETON)]
class SingletonService
{
    public function process(): void
    {
        echo "处理业务逻辑";
    }
}

// 原型模式（每次从容器获取都会创建新实例）
#[Scope(Scope::PROTOTYPE)]
class PrototypeService
{
    public function process(): void
    {
        echo "处理业务逻辑";
    }
}
```

### @Dependence

依赖注解，用于定义类的依赖提供者。

```php
use Larmias\Di\Annotation\Dependence;

#[Dependence(provider: 'ServiceProvider')]
class DependentService
{
    // 服务提供者将负责注册此服务
}

#[Dependence(provider: 'CustomServiceProvider', force: false)]
class OptionalDependentService
{
    // 如果服务已存在，则不强制覆盖
}
```

### @Initialize

初始化注解，用于标记类的初始化方法。

```php
use Larmias\Di\Annotation\Initialize;

class Service
{
    #[Initialize]
    public function init(): void
    {
        // 在实例化后自动调用此方法
        $this->setup();
    }

    private function setup(): void
    {
        // 初始化逻辑
    }
}
```

## AOP 注解

### @Aspect

切面注解，用于定义切面类。

```php
use Larmias\Di\Annotation\Aspect;
use Larmias\Di\Aop\AbstractAspect;
use Larmias\Di\Aop\JoinPoint;

#[Aspect(classes: [UserService::class])]
class LoggingAspect extends AbstractAspect
{
    public function process(JoinPoint $joinPoint)
    {
        echo "方法调用前：" . $joinPoint->getMethodName();

        $result = $joinPoint->process();

        echo "方法调用后：" . $joinPoint->getMethodName();

        return $result;
    }
}

// 基于注解的切面
#[Aspect(annotations: [Cacheable::class])]
class CacheAspect extends AbstractAspect
{
    public function process(JoinPoint $joinPoint)
    {
        // 检查缓存
        $cacheKey = $this->getCacheKey($joinPoint);
        $cached = $this->cache->get($cacheKey);

        if ($cached !== null) {
            return $cached;
        }

        // 执行原方法
        $result = $joinPoint->process();

        // 设置缓存
        $this->cache->set($cacheKey, $result);

        return $result;
    }

    private function getCacheKey(JoinPoint $joinPoint): string
    {
        return $joinPoint->getClassName() . '::' . $joinPoint->getMethodName();
    }
}
```

### @Invoke

调用解析器注解，用于自定义方法调用解析。

```php
use Larmias\Di\Annotation\Invoke;
use Larmias\Di\Invoker\AbstractInvokeResolver;

#[Invoke(classes: [SpecialService::class])]
class CustomInvokeResolver extends AbstractInvokeResolver
{
    public static function process(Closure $process, array $args): mixed
    {
        // 在方法调用前执行
        echo "自定义调用解析器开始";

        // 执行原方法
        $result = $process();

        // 在方法调用后执行
        echo "自定义调用解析器结束";

        return $result;
    }
}

// 基于注解的调用解析器
#[Invoke(annotations: [Transaction::class])]
class TransactionInvokeResolver extends AbstractInvokeResolver
{
    public static function process(Closure $process, array $args): mixed
    {
        // 开始事务
        Db::beginTransaction();

        try {
            // 执行原方法
            $result = $process();

            // 提交事务
            Db::commit();

            return $result;
        } catch (\Exception $e) {
            // 回滚事务
            Db::rollBack();

            throw $e;
        }
    }
}
```

## 事件注解

### @Listener

事件监听器注解，用于标记事件监听器类。

```php
use Larmias\Event\Annotation\Listener;
use Larmias\Contracts\EventInterface;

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
        // 发送欢迎邮件
        $this->emailService->sendWelcomeEmail($event->user);
    }
}
```

## 配置注解

### @Value

配置值注解，用于注入配置值。

```php
use Larmias\Config\Annotation\Value;

class AppConfig
{
    #[Value('app.name')]
    private string $appName;

    #[Value('app.debug')]
    private bool $debug;

    #[Value('app.timeout', 30)]
    private int $timeout;

    public function getAppName(): string
    {
        return $this->appName;
    }

    public function isDebug(): bool
    {
        return $this->debug;
    }

    public function getTimeout(): int
    {
        return $this->timeout;
    }
}
```

## 常量注解

### @Dict

字典常量注解，用于定义字典常量。

```php
use Larmias\Constants\Annotation\Dict;
use Larmias\Constants\AbstractConstants;

#[Dict]
class UserStatus extends AbstractConstants
{
    public const INACTIVE = 0;
    public const ACTIVE = 1;
    public const BANNED = 2;

    protected static array $dict = [
        self::INACTIVE => '未激活',
        self::ACTIVE => '正常',
        self::BANNED => '已禁用',
    ];
}

// 使用
$status = UserStatus::ACTIVE;
$text = UserStatus::getText($status); // "正常"
```

### @Text

文本常量注解，用于定义文本常量。

```php
use Larmias\Constants\Annotation\Text;
use Larmias\Constants\AbstractConstants;

#[Text]
class ErrorMessages extends AbstractConstants
{
    public const USER_NOT_FOUND = '用户不存在';
    public const INVALID_PASSWORD = '密码错误';
    public const ACCOUNT_LOCKED = '账户已锁定';
}

// 使用
$message = ErrorMessages::USER_NOT_FOUND; // "用户不存在"
```

## 自定义注解

### 创建自定义注解

```php
use Larmias\Di\Annotation\AbstractAnnotation;
use Attribute;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
class CustomAnnotation extends AbstractAnnotation
{
    public function __construct(
        public string $value = '',
        public array $options = []
    ) {}
}
```

### 处理自定义注解

```php
use Larmias\Di\Annotation\Handler\AbstractAnnotationHandler;

class CustomAnnotationHandler extends AbstractAnnotationHandler
{
    public function handle(object $object, array $annotations): void
    {
        foreach ($annotations as $annotation) {
            if ($annotation instanceof CustomAnnotation) {
                // 处理自定义注解
                $this->processCustomAnnotation($object, $annotation);
            }
        }
    }

    private function processCustomAnnotation(object $object, CustomAnnotation $annotation): void
    {
        // 实现自定义逻辑
        echo "处理自定义注解：" . $annotation->value;
    }
}
```
