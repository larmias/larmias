# 注解

Larmias 基于 PHP 8 原生 Attribute 实现注解系统，配合类扫描（`ClassScanner`）与注解处理器（`AnnotationHandlerInterface`）完成依赖注入、AOP、事件监听、配置注入等能力。注解本身只是元数据标记，真正生效依赖对应的处理器在扫描阶段被注册。

## 注解与处理器机制

注解由三部分协作完成：

1. **注解类**：如 `Inject`、`Scope`，通过 `#[Attribute(...)]` 声明可用的目标（类、方法、属性、类常量）。
2. **注解处理器**：实现 `Larmias\Contracts\Annotation\AnnotationHandlerInterface`，包含 `collect(array $param)` 与 `handle()` 两个方法；`collect()` 在扫描阶段收集注解信息，`handle()` 完成注册。
3. **扫描与收集**：`Larmias\Di\AnnotationCollector` 汇总所有注解，服务发现阶段交给对应处理器。

自定义处理器可通过服务提供者的 `addAnnotationHandler()` 注册：

```php
use Larmias\Framework\ServiceProvider;

class AnnotationServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->addAnnotationHandler(
            [MyAnnotation::class],   // 一个或多个注解类
            MyAnnotationHandler::class
        );
    }
}
```

处理器接口定义：

```php
namespace Larmias\Contracts\Annotation;

interface AnnotationHandlerInterface
{
    // 收集阶段：param 含 type/class/property/method/value 等信息
    public function collect(array $param): void;

    // 处理阶段
    public function handle(): void;
}
```

## 依赖注入注解

### @Inject

属性注入注解，目标为属性（`TARGET_PROPERTY`）。

```php
use Larmias\Di\Annotation\Inject;

class UserController
{
    // 未指定 name 时，取属性的类型名作为容器标识
    #[Inject]
    private UserService $userService;

    // 指定容器标识
    #[Inject('custom.service')]
    private ServiceInterface $customService;

    // 传入构造参数
    #[Inject(args: ['param1', 'param2'])]
    private Service $serviceWithArgs;

    // required=false 时，解析失败不抛异常
    #[Inject(required: false)]
    private ?OptionalService $optionalService;

    // scope 可覆盖被注入对象的生命周期
    #[Inject(scope: \Larmias\Di\Annotation\Scope::PROTOTYPE)]
    private Service $freshService;
}
```

构造参数（完整签名）：

```php
public function __construct(
    public ?string $name = null,     // 容器标识，缺省时取属性类型名
    public array $args = [],         // make() 的构造参数
    public bool $required = true,    // 解析失败是否抛异常
    public ?string $scope = null,    // singleton / prototype，覆盖默认行为
)
```

::: warning
未指定 `name` 且属性没有类型（或类型为内置类型）时，会抛出 `Inject annotation must have type`。
:::

### @Scope

作用域注解，可用于类或属性（`TARGET_CLASS | TARGET_PROPERTY`）。

```php
use Larmias\Di\Annotation\Scope;

#[Scope(Scope::SINGLETON)]   // 单例：每次从容器获取都是同一实例
class SingletonService {}

#[Scope(Scope::PROTOTYPE)]   // 原型：每次获取都创建新实例
class PrototypeService {}
```

| 常量 | 值 | 说明 |
| --- | --- | --- |
| `Scope::SINGLETON` | `singleton` | 单例 |
| `Scope::PROTOTYPE` | `prototype` | 原型 |

`Scope` 构造参数默认是 `Scope::PROTOTYPE`。容器在 `make()` 时读取类级 `Scope` 注解决定是否缓存实例；`#[Inject]` 的属性级 `Scope` 会覆盖被注入对象的默认行为。

### @Dependence

依赖注解，目标为类。用于声明当前类应由哪个服务提供者注册到容器。

```php
use Larmias\Di\Annotation\Dependence;

#[Dependence(provider: ServiceProvider::class)]
class DependentService {}

// force=false 时使用 bindIf：若容器已有绑定则不覆盖
#[Dependence(provider: CustomServiceProvider::class, force: false)]
class OptionalDependentService {}
```

| 参数 | 默认值 | 说明 |
| --- | --- | --- |
| `provider` | `null` | 服务提供者类名，缺省时用当前类自身 |
| `force` | `true` | `true` 用 `bind()`，`false` 用 `bindIf()` |

### @Initialize

初始化注解，目标为方法（`TARGET_METHOD`）。标记的方法在对象实例化后由容器通过 `invoke()` 调用，可声明依赖参数由容器自动注入。

```php
use Larmias\Di\Annotation\Initialize;

class Service
{
    #[Initialize]
    public function init(LoggerInterface $logger): void
    {
        $logger->info('service initialized');
    }
}
```

## AOP 注解

### @Aspect

切面注解，目标为类。切面类需实现 `Larmias\Contracts\Aop\AspectInterface`，在 `process()` 中接收 `JoinPointInterface`。

```php
use Larmias\Contracts\Aop\AspectInterface;
use Larmias\Contracts\Aop\JoinPointInterface;
use Larmias\Di\Annotation\Aspect;

#[Aspect(classes: [UserService::class])]
class LoggingAspect implements AspectInterface
{
    public function process(JoinPointInterface $joinPoint)
    {
        echo "方法调用前\n";
        $result = $joinPoint->process();   // 执行原方法
        echo "方法调用后\n";
        return $result;
    }
}
```

也可以按注解匹配：

```php
#[Aspect(annotations: [Cacheable::class])]
class CacheAspect implements AspectInterface
{
    public function process(JoinPointInterface $joinPoint)
    {
        $key = get_class($joinPoint) . '::' . spl_object_id($joinPoint);
        // 命中缓存则直接返回，否则执行 $joinPoint->process()
        return $joinPoint->process();
    }
}
```

| 参数 | 说明 |
| --- | --- |
| `classes` | 要切入的类名数组 |
| `annotations` | 要切入的注解类名数组 |

::: tip
`JoinPointInterface` 只定义了 `process()` 方法。切面通过 AST 代理在编译期织入，生成代理类后由容器加载。
:::

### @Invoke

调用解析器注解，目标为类。与 `@Aspect` 类似，但作用于方法调用解析流程（由 `InvokeResolver` 统一处理）。解析器类同样实现 `AspectInterface`。

```php
use Larmias\Contracts\Aop\AspectInterface;
use Larmias\Contracts\Aop\JoinPointInterface;
use Larmias\Di\Annotation\Invoke;

#[Invoke(classes: [SpecialService::class])]
class CustomInvokeResolver implements AspectInterface
{
    public function process(JoinPointInterface $joinPoint)
    {
        echo "调用前\n";
        $result = $joinPoint->process();
        echo "调用后\n";
        return $result;
    }
}

// 基于注解匹配
#[Invoke(annotations: [Transactional::class])]
class TransactionInvokeResolver implements AspectInterface
{
    public function process(JoinPointInterface $joinPoint)
    {
        Db::beginTransaction();
        try {
            $result = $joinPoint->process();
            Db::commit();
            return $result;
        } catch (\Throwable $e) {
            Db::rollBack();
            throw $e;
        }
    }
}
```

## 事件注解

### @Listener

事件监听器注解，目标为类（`TARGET_CLASS`），本身没有构造参数。它只负责**标记**监听器类，使服务发现将其收集到 `listeners` 配置中。

监听器类需实现 `Larmias\Event\Contracts\ListenerInterface`：

```php
use Larmias\Event\Annotation\Listener;
use Larmias\Event\Contracts\ListenerInterface;

class UserRegisteredEvent
{
    public function __construct(public User $user) {}
}

#[Listener]
class UserRegisteredListener implements ListenerInterface
{
    public function __construct(private EmailService $emailService) {}

    // 返回该监听器感兴趣的事件类列表，支持接口/父类（按 instanceof 匹配）
    public function listen(): array
    {
        return [UserRegisteredEvent::class];
    }

    // 事件处理方法名固定为 process
    public function process(object $event): void
    {
        $this->emailService->sendWelcomeEmail($event->user);
    }
}
```

::: warning
监听器方法名是 `listen()` 与 `process(object $event)`，不是 `handle()`。事件类型由 `listen()` 返回值决定，`#[Listener]` 注解不接收事件类参数。
:::

## 配置注解

### @Value

配置值注解，目标为属性（`TARGET_PROPERTY`）。

```php
use Larmias\Config\Annotation\Value;

class AppConfig
{
    #[Value('app.name')]
    private string $appName;

    #[Value('app.debug')]
    private bool $debug;

    #[Value('app.timeout', 30)]       // 第二个参数为默认值
    private int $timeout;
}
```

构造参数：`__construct(public ?string $key = null, public mixed $default = null)`。处理器 `ValueAnnotationHandler` 通过容器的 `resolving()` 回调，在对象解析时用 `$config->get($key, $default)` 为属性赋值。

## 常量注解

常量组件通过类常量上的注解构建字典，配合 `AbstractConstants` 的 `__callStatic()` 提供 `getXxx()` 形式的取值方法。

### @Dict

字典注解，目标为**类常量**（`TARGET_CLASS_CONSTANT`），接收一个 `value` 数组，用于为常量附加多个字典字段。

```php
use Larmias\Constants\AbstractConstants;
use Larmias\Constants\Annotation\Dict;

class UserStatus extends AbstractConstants
{
    #[Dict(['text' => '未激活', 'code' => 'inactive'])]
    public const INACTIVE = 0;

    #[Dict(['text' => '正常', 'code' => 'active'])]
    public const ACTIVE = 1;

    #[Dict(['text' => '已禁用', 'code' => 'banned'])]
    public const BANNED = 2;
}

UserStatus::getText(UserStatus::ACTIVE); // "正常"
UserStatus::getCode(UserStatus::BANNED); // "banned"
UserStatus::all();                       // [0 => [...], 1 => [...], 2 => [...]]
```

### @Text

文本注解，目标同样为类常量，接收字符串 `text`，等价于 `#[Dict(['text' => ...])]` 的简写。

```php
use Larmias\Constants\AbstractConstants;
use Larmias\Constants\Annotation\Text;

class ErrorMessages extends AbstractConstants
{
    #[Text('用户不存在')]
    public const USER_NOT_FOUND = 'USER_NOT_FOUND';

    #[Text('密码错误')]
    public const INVALID_PASSWORD = 'INVALID_PASSWORD';
}

ErrorMessages::getText(ErrorMessages::USER_NOT_FOUND); // "用户不存在"
```

`AbstractConstants` 支持枚举常量：`BackedEnum` 取 `value`，纯枚举取 `name`。文本值为字符串时会尝试翻译（容器中存在 `TranslatorInterface` 时调用 `trans()`）。

## 自定义注解

### 创建注解类

注解类通常继承 `Larmias\Di\Annotation\AbstractAnnotation`（提供 `toArray()`），并使用 `#[Attribute]` 声明目标。

```php
use Attribute;
use Larmias\Di\Annotation\AbstractAnnotation;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
class CustomAnnotation extends AbstractAnnotation
{
    public function __construct(
        public string $value = '',
        public array $options = []
    ) {}
}
```

### 实现处理器

```php
use Larmias\Contracts\Annotation\AnnotationHandlerInterface;

class CustomAnnotationHandler implements AnnotationHandlerInterface
{
    public function collect(array $param): void
    {
        if ($param['type'] !== 'class') {
            return;
        }
        /** @var CustomAnnotation $annotation */
        $annotation = $param['value'][0];
        // 保存 $param['class'] 与 $annotation 的信息
    }

    public function handle(): void
    {
        // 完成注册逻辑
    }
}
```

最后通过服务提供者的 `addAnnotationHandler([CustomAnnotation::class], CustomAnnotationHandler::class)` 注册即可生效。
