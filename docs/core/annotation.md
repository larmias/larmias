# 注解

Larmias 基于 PHP 8 原生 Attribute 实现注解系统，配合类扫描（`ClassScanner`）、注解收集器（`AnnotationCollector`）与处理器（`AnnotationHandlerInterface`）完成依赖注入、AOP、事件监听、配置注入等能力。注解本身只是元数据标记，真正生效依赖对应处理器在扫描阶段被注册。

::: tip 两类注解
本文前大部分注解走「扫描 → 收集 → 处理器」链路；**常量注解 `#[Dict]` / `#[Text]` 例外**，它们由 `AbstractConstants` 在调用时直接反射读取，不经过扫描与处理器。
:::

## 注解与处理器机制

### 角色分工

| 角色 | 说明 |
| --- | --- |
| 注解类 | 如 `Inject`、`Scope`，用 `#[Attribute(...)]` 声明允许的目标（类、方法、属性、方法参数、类常量） |
| `AnnotationInterface` | `Larmias\Di\Annotation` 负责反射解析类/属性/方法/方法参数，并分发给处理器 |
| `AnnotationCollector` | 静态收集所有解析结果，`all()` 输出统一结构 |
| `AnnotationHandlerInterface` | `collect(array $param)` 收集阶段保存信息，`handle()` 完成注册 |

### 解析与收集

`Annotation::parse()` 会处理：

1. **类注解**：沿父类递归读取并 `array_merge(父类, 子类)`，子类同名注解覆盖父类；
2. **属性注解**；
3. **方法注解**及其**方法参数注解**。

**不会解析类常量注解**（`#[Dict]` / `#[Text]` 因此走独立路径）。

`AnnotationCollector::all()` 输出的每项结构：

| `type` | 额外字段 | 说明 |
| --- | --- | --- |
| `class` | `class` | 类注解 |
| `property` | `class`、`property` | 属性注解 |
| `method` | `class`、`method` | 方法注解 |
| `method_param` | `class`、`method`、`param` | 方法参数注解 |

其中 `value` 始终是**该注解类的实例数组**（同一位置可标注多个同类 Attribute），`annotation` 是注解类名。

### 处理顺序

```text
DiServiceProvider::boot()
  └─ ClassScanner::scan()
       ├─ 加载已有 AOP 代理 classmap
       ├─ 扫描 include_path 生成类映射
       └─ Annotation::parse() → AnnotationCollector
            └─ Annotation::handle()
                 ├─ 对每个注解调用对应 handler->collect()
                 └─ 每个 handler 调用一次 handle()

ServiceDiscover::annotation()   // 服务发现子进程内稍后执行
  └─ 读取 AnnotationCollector 中的 #[Provider]/#[Command]/#[Server] 等 → runtime/services.php
```

`Annotation::addHandler()` 每个注解只保留**一个**处理器，重复注册后者覆盖前者。`DiServiceProvider` 注册 `#[Inject]`、`#[Initialize]`、`#[Invoke]`、`#[Aspect]`、`#[Dependence]`；`ConfigServiceProvider` 注册 `#[Value]`；框架启动器会把 `#[AnnotationHandler]` 发现的处理器也注册进来。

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

::: warning 注册时机
处理器必须在类扫描**之前**注册。`boot()` 阶段调用时，若扫描已在更早的提供者中完成，则本轮扫描不会使用该处理器；需要更早生效时可在 `register()` 中注册，或调整提供者依赖顺序。
:::

处理器接口定义：

```php
namespace Larmias\Contracts\Annotation;

interface AnnotationHandlerInterface
{
    // 收集阶段：param 含 type/class/annotation/value，及 property/method/param
    public function collect(array $param): void;

    // 处理阶段：所有 collect() 完成后，每个处理器调用一次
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

构造参数：

```php
public function __construct(
    public ?string $name = null,     // 容器标识，缺省时取属性类型名
    public array $args = [],         // make() 的构造参数
    public bool $required = true,    // 解析失败是否抛异常
    public ?string $scope = null,    // singleton / prototype，覆盖默认行为
)
```

实现上，`InjectAnnotationHandler` 在构造时向容器注册全局 `resolving()` 回调，解析对象时按类名找到属性列表并逐个 `make()` 赋值。因此**注解生效的前提是处理器已被扫描注册**。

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

| 常量 | 值 | 行为 |
| --- | --- | --- |
| `Scope::SINGLETON` | `singleton` | 始终缓存实例 |
| `Scope::PROTOTYPE` | `prototype` | 始终新建实例 |

`Scope` 构造参数默认是 `Scope::PROTOTYPE`；容器 `make()` 读取类级注解决定是否缓存。`#[Inject(scope: ...)]` 的属性级设置会覆盖被注入对象的默认行为。详见[依赖注入 · 作用域](./container.md#作用域)。

### @Dependence

依赖注解，目标为类（`TARGET_CLASS`）。用于把当前类绑定到某个**容器标识**（接口名或字符串 ID）。

```php
use Larmias\Di\Annotation\Dependence;

#[Dependence(provider: LoggerInterface::class)]
class FileLogger implements LoggerInterface {}

// force=false 时使用 bindIf：容器已有绑定则不覆盖
#[Dependence(provider: 'cache.store', force: false)]
class ArrayStore implements StoreInterface {}
```

| 参数 | 默认值 | 说明 |
| --- | --- | --- |
| `provider` | `null` | 要绑定到的容器标识；缺省时使用当前类名自身 |
| `force` | `true` | `true` 用 `bind()`，`false` 用 `bindIf()` |

扫描时执行的效果等价于：

```php
$container->bind($provider ?: $currentClass, $currentClass);
```

::: warning
`provider` 是容器中的**抽象/标识**，不是 `ServiceProvider` 类名。原文档中写作"服务提供者类名"的描述并不符合当前实现。
:::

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

`InitializeAnnotationHandler` 以优先级 `998` 注册解析回调；`#[Inject]` / `#[Value]` 使用默认优先级 `999`，按数值降序执行，因此**先注入属性、后执行初始化方法**。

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
        $result = $joinPoint->process();   // 执行原方法或下一个切面
        echo "方法调用后\n";
        return $result;
    }
}
```

按注解匹配：

```php
#[Aspect(annotations: [Cacheable::class])]
class CacheAspect implements AspectInterface
{
    public function process(JoinPointInterface $joinPoint)
    {
        // 命中缓存则直接返回，否则执行 $joinPoint->process()
        return $joinPoint->process();
    }
}
```

| 参数 | 说明 |
| --- | --- |
| `classes` | 类名（匹配该类全部方法）或 `类名::方法名` |
| `annotations` | 注解类名（匹配所有标注该注解的类/方法）或 `注解类名::方法名` |

切面实例优先从 `ApplicationContext` 容器解析，未设置容器时直接 `new`；多个切面通过 `Pipeline` 依次执行。代理类由 AST 改写生成，除 `__construct` 外的方法都会插入 `self::__callViaProxy()` 调用，详见[依赖注入 · AOP](./container.md#aop-与代理类)。

### @Invoke

调用解析器注解，目标为类。与 `@Aspect` 类似，但作用于 `invokeMethod()` 调用链，由 `InvokeResolver` 统一处理；解析器类同样实现 `AspectInterface`。

```php
use Larmias\Contracts\Aop\AspectInterface;
use Larmias\Contracts\Aop\JoinPointInterface;
use Larmias\Di\Annotation\Invoke;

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

`#[Invoke]` 匹配规则与 `#[Aspect]` 相同（`classes` / `annotations`，支持 `::方法名`）。区别是：它只对**对象方法调用**生效（`Container::invokeMethod()` 中的 `Invoker::INVOKE_METHOD` 回调），闭包、函数与静态方法调用不会经过它。

## 框架与事件注解

这些注解由 `ServiceDiscover` 收集到 `runtime/services.php`，详见[服务发现](./provider.md#服务发现)。

| 注解 | 命名空间 | 收集为 | 参数 |
| --- | --- | --- | --- |
| `#[Provider]` | `Larmias\Framework\Annotation` | 服务提供者 | 无 |
| `#[Command]` | `Larmias\Command\Annotation` | 命令 | 无 |
| `#[Process]` | `Larmias\Process\Annotation` | 工作进程 | `name`、`num`、`timespan`、`enableCoroutine`、`enabled` |
| `#[Server]` | `Larmias\Framework\Annotation` | 服务器 worker | `type`、`host`、`port`、`name`、`num`、`settings`、`enableCoroutine`、`enabled` |
| `#[AnnotationHandler]` | `Larmias\Framework\Annotation` | 注解处理器 | `annotations` |
| `#[Listener]` | `Larmias\Event\Annotation` | 事件监听器 | 无 |

### @Listener

事件监听器注解，目标为类（`TARGET_CLASS`），本身没有构造参数。监听器类需实现 `Larmias\Event\Contracts\ListenerInterface`：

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

    // 返回感兴趣的事件类列表，支持接口/父类（按 instanceof 匹配）
    public function listen(): array
    {
        return [UserRegisteredEvent::class];
    }

    public function process(object $event): void
    {
        $this->emailService->sendWelcomeEmail($event->user);
    }
}
```

::: warning
监听器方法名是 `listen()` 与 `process(object $event)`，不是 `handle()`。`#[Listener]` 注解不接收事件类参数，事件类型完全由 `listen()` 决定。
:::

### @Server 与 @Process

```php
use Larmias\Framework\Annotation\Server;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Process\Annotation\Process;

#[Server(type: WorkerType::HTTP_SERVER, host: '0.0.0.0', port: 9501, num: 4)]
class HttpServer {}

#[Process(name: 'queue', num: 2, timespan: 1000)]
class QueueWorker {}
```

两个注解都被转换为引擎 `workers` 配置；`num` 缺省时 `@Server` 取 CPU 核数、`@Process` 默认为 `1`。完整参数表见[服务提供者](./provider.md#server-注解)。

### @AnnotationHandler

用于声明自定义注解与处理器的映射：

```php
use Larmias\Di\Annotation\Handler\AbstractAnnotationHandler;
use Larmias\Framework\Annotation\AnnotationHandler;

#[AnnotationHandler(annotations: [MyAnnotation::class, AnotherAnnotation::class])]
class MyAnnotationHandler extends AbstractAnnotationHandler {}
```

框架启动器在 `BootServiceProvider::register()` 中读取发现结果，调用 `addAnnotationHandler()` 完成注册。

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

构造参数：`__construct(public ?string $key = null, public mixed $default = null)`。`ValueAnnotationHandler` 通过容器的 `resolving()` 回调，在对象解析时用 `$config->get($key, $default)` 为属性赋值。

::: warning
`#[Value]` 的处理器来自 `larmias/config` 的 `ConfigServiceProvider`；若该组件未安装，注解不会被注册，属性也不会被赋值。
:::

## 常量注解

`#[Dict]` 与 `#[Text]` 标注在**类常量**上，由 `Larmias\Constants\Traits\GetterTrait` 在调用 `all()` 时直接反射读取，**不经过 `ClassScanner` / `AnnotationCollector` / 处理器**，也不需要服务发现缓存。

### @Dict

字典注解，接收一个 `value` 数组，为常量附加多个字典字段。

```php
use Larmias\Constants\AbstractConstants;
use Larmias\Constants\Annotation\Dict;

class UserStatus extends AbstractConstants
{
    #[Dict(['text' => '未激活', 'code' => 'inactive'])]
    public const INACTIVE = 0;

    #[Dict(['text' => '正常', 'code' => 'active'])]
    public const ACTIVE = 1;
}

UserStatus::getText(UserStatus::ACTIVE); // "正常"
UserStatus::getCode(UserStatus::INACTIVE); // "inactive"
UserStatus::all(); // [0 => ['text'=>'未激活','code'=>'inactive'], 1 => ['text'=>'正常','code'=>'active']]
```

### @Text

文本注解，接收字符串 `text`，等价于 `#[Dict(['text' => ...])]` 的简写。

```php
use Larmias\Constants\AbstractConstants;
use Larmias\Constants\Annotation\Text;

class ErrorMessages extends AbstractConstants
{
    #[Text('用户不存在')]
    public const USER_NOT_FOUND = 'USER_NOT_FOUND';
}

ErrorMessages::getText(ErrorMessages::USER_NOT_FOUND); // "用户不存在"
```

`AbstractConstants::getXxx()` 通过 `__callStatic()` 转发给 `GetterTrait::getValue()`：方法名去掉 `get` 前缀并转小写作为字典键，第一个参数是常量值；字符串结果会尝试翻译（容器中存在 `TranslatorInterface` 时调用 `trans($key, $vars, $locale)`，可继续传第二、三个参数作为变量与语言）。

枚举可改用 `EnumConstantsTrait`：实例上用 `$case->getText()`，静态上用 `EnumClass::getText($case)`，内部会把 `BackedEnum` 转成 `value`、纯枚举转成 `name`。

## 自定义注解

### 创建注解类

注解类通常继承 `Larmias\Di\Annotation\AbstractAnnotation`（提供把公开属性导出为数组的 `toArray()`），并使用 `#[Attribute]` 声明目标。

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

最后通过服务提供者的 `addAnnotationHandler([CustomAnnotation::class], CustomAnnotationHandler::class)` 注册即可生效。若处理器需要在对象解析时介入，可在其构造函数中调用 `$container->resolving(...)`（参考 `InjectAnnotationHandler`）。
