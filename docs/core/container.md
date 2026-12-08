# 依赖注入

Larmias 的依赖注入容器（`Larmias\Di\Container`，下称容器）负责管理类的依赖关系与实例生命周期。它实现了 `Larmias\Contracts\ContainerInterface`（继承 PSR-11 `ContainerInterface`）、`ArrayAccess`、`IteratorAggregate` 与 `Countable`，并在此之上提供构造/方法/属性注入、作用域、解析回调和基于 AST 代理的 AOP。

## 安装与服务注册

```bash
composer require larmias/di
```

包要求 PHP >= 8.1，依赖 `larmias/contracts`、`larmias/support`、`larmias/pipeline`。AOP 代理生成使用 `nikic/php-parser`（根项目已声明 `^5.6`）。

`DiServiceProvider` 在 `register()` 中绑定：

| 接口 | 实现 |
| --- | --- |
| `Contracts\Annotation\AnnotationInterface` | `Larmias\Di\Annotation` |
| `Contracts\Aop\AopInterface` | `Larmias\Di\Aop` |
| `Contracts\Di\ClassScannerInterface` | `Larmias\Di\ClassScanner` |

并注册 `#[Inject]`、`#[Initialize]`、`#[Invoke]`、`#[Aspect]`、`#[Dependence]` 五个注解处理器。`boot()` 发布 `config/aop.php` 并执行类扫描，详见[注解](./annotation.md)与后文「AOP」。

### 获取容器实例

```php
use Larmias\Context\ApplicationContext;
use Larmias\Contracts\ContainerInterface;
use Larmias\Di\Container;
use function Larmias\Framework\app;

$container = Container::getInstance();          // Di 容器单例，不存在时自动创建
$container = new Container();
Container::setInstance($container);             // 设为全局单例（传 null 可清空）

ApplicationContext::setContainer($container);   // 设置应用上下文容器
$container = ApplicationContext::getContainer();
$container = app()->getContainer();             // 应用容器
```

`Container::getInstance()` 与 `ApplicationContext::getContainer()` 是两个独立的静态持有者；框架启动时通常把 `Container` 单例同时注册到 `ApplicationContext`，因此二者一般是同一对象。AOP 切面实例通过 `ApplicationContext` 容器解析。

容器构造时会自动把自身绑定为 `Container::class`、`ContainerInterface::class` 和 `Psr\Container\ContainerInterface::class` 三个实例，这也是 `count($container)` 至少为 3 的原因。

## 绑定与解析

### 绑定

```php
$container->bind(InterfaceName::class, ConcreteClass::class); // 接口 → 实现（别名）
$container->bind('service', fn($container) => new Service());  // 闭包工厂
$container->bind('service', new Service());                    // 已有实例
$container->bind([Service1::class, Service2::class]);          // 批量绑定自身
$container->bindIf(LoggerInterface::class, FileLogger::class); // 未被占用时才绑定
```

`bind(string|array $abstract, mixed $concrete = null, bool $force = true): ContainerInterface` 的行为：

- `$concrete` 为假值（含 `null`）时退化为 `$abstract` 自身；
- 对象实例（非 `Closure`）直接写入实例表；类名字符串写入绑定表作为别名；闭包写入绑定表作为工厂；
- `$force = false` 等价于 `bindIf()`：仅在尚未绑定时生效；
- `getAlias()` 会沿着字符串别名递归解析到最终标识，所以 `bind('a', 'b'); bind('b', 'c')` 后 `getAlias('a') === 'c'`，别名共享同一个缓存实例。

::: warning
`getAlias()` 对循环别名没有检测，形成环会导致无限递归。
:::

### 解析

```php
$service = $container->get(Service::class);                   // 等价于 make($id)
$service = $container->make(Service::class, ['name' => 'a']);  // 带构造参数
$fresh = $container->make(Service::class, [], true);           // 强制创建新实例
```

`make()` 的解析顺序：

1. `getAlias()` 归一化标识；
2. 若实例表中已有且 `$newInstance = false`，直接返回缓存（**不会触发解析回调**）；
3. 若绑定的是闭包工厂，通过 `invokeFunction()` 调用并注入其参数；否则反射实例化 `$abstract`；
4. 触发 `resolving()` 注册的全局回调与该类专属回调；
5. 读取类上的 `#[Scope]`：原型强制不缓存，单例强制缓存；
6. 需要缓存时写入实例表，以归一化后的标识为键。

### 参数绑定规则

构造函数、方法、闭包的参数统一由 `Larmias\Support\Reflection\Parameter` 处理：

- 数字索引数组按位置绑定，关联数组按参数名绑定，找不到原名时尝试 snake_case 名称；
- 类类型参数：若传入值中第一个元素是该类实例则直接使用，否则交给容器 `make()` 解析；解析失败时若参数有默认值则用默认值，否则抛出 `InvalidArgumentException: method param miss:...`；
- 其余参数依次为显式值 → 默认值 → 抛异常。

```php
class Report
{
    public function __construct(private LoggerInterface $logger, private string $title = 'default') {}
}

// $logger 由容器解析，$title 使用默认值
$report = $container->make(Report::class);
// 显式覆盖：$logger 必须传 LoggerInterface 实例（对象参数取第一个值）
$report = $container->make(Report::class, [new FileLogger(), '自定义标题']);
```

::: warning
对象类型参数总是从参数数组的**第一个元素**取值（不考虑关联键），因此用命名数组传入对象实例不会命中；需要避免被覆盖时不要传该参数，让容器自行解析。
:::

### 检查与解绑

```php
$container->has('service');     // 仅检查绑定表（bindings）
$container->exists('service');  // 仅检查实例表（instances）
$container->unbind('service');  // 仅移除实例表中的实例，返回 true
```

::: warning 当前实现与测试预期不一致
`has()` 只看绑定表：绑定一个已有对象实例后 `has()` 为 `false`，未绑定的类被 `make()` 解析后 `has()` 也为 `false`；`unbind()` 只删实例、不删绑定，之后仍可解析出工厂产生的新实例。仓库中 `tests/Di/ContainerTest.php` 有 3 个用例期望相反语义，当前运行会失败。修改容器行为或编写代码时请以当前实现为准。
:::

## 作用域

作用域通过 `#[Scope]` 注解声明，可作用于类或属性。

```php
use Larmias\Di\Annotation\Scope;

#[Scope(Scope::SINGLETON)]
class SingletonService {}

#[Scope(Scope::PROTOTYPE)]
class PrototypeService {}
```

| 常量 | 值 | 行为 |
| --- | --- | --- |
| `Scope::SINGLETON` | `singleton` | 始终缓存实例，即使 `make(..., newInstance: true)` |
| `Scope::PROTOTYPE` | `prototype` | 始终新建实例，即使 `newInstance = false` |

属性注解的默认值就是 `Scope::PROTOTYPE`，但容器默认行为是缓存；未标注 `#[Scope]` 的类由 `make()` 的 `$newInstance` 参数决定。`#[Inject(scope: ...)]` 可以覆盖被注入对象的作用域，详见[注解 · @Scope](./annotation.md#scope)。

## 注入方式

### 构造函数注入

容器在反射实例化时自动解析类类型的构造参数，可递归注入依赖。

```php
class OrderService
{
    public function __construct(
        private Repository $repository,
        private LoggerInterface $logger,
    ) {}
}

$service = $container->make(OrderService::class);
```

### 方法调用注入

`invoke()` 会根据 callable 类型自动分派：闭包/字符串函数走 `invokeFunction()`，数组或 `Class@method` / `Class::method` 走 `invokeMethod()`。

```php
$container->invoke(function (Service $service, string $name = 'guest') {
    return $service->greet($name);
}, ['name' => 'Larmias']);

$container->invoke([Service::class, 'handle']);          // 类名会自动实例化
$container->invoke([$serviceInstance, 'handle'], [1, 2]);
$container->invoke('App\Service\Handler@handle');        // 字符串形式
$container->invokeMethod([Service::class, 'privateMethod'], [], accessible: true);
```

- `invokeMethod([Service::class, 'method'])` 每次都会通过反射**新建** Service 实例，且该过程绕开容器绑定表与解析回调；若要用已有实例，请传 `[$object, 'method']`。
- `$accessible = true` 时允许调用非公开方法。

### 属性注入

`#[Inject]` 由 `InjectAnnotationHandler` 通过全局 `resolving()` 回调实现，因此**必须先经过类扫描注册处理器**，否则注解不会生效。

```php
use Larmias\Di\Annotation\Inject;

class Controller
{
    #[Inject]
    private Service $service;                 // 未指定 name 时取属性类型名

    #[Inject('custom.service')]
    private Service $customService;

    #[Inject(args: ['param1', 'param2'])]
    private Service $serviceWithArgs;

    #[Inject(required: false)]
    private ?OptionalService $optional;       // 解析失败不抛异常

    #[Inject(scope: \Larmias\Di\Annotation\Scope::PROTOTYPE)]
    private Service $freshService;
}
```

未指定 `name` 且属性缺少类型或类型为内置类型时抛 `RuntimeException: Inject annotation must have type`。完整参数见[注解 · @Inject](./annotation.md#inject)。

### 初始化与依赖声明

```php
use Larmias\Di\Annotation\Dependence;
use Larmias\Di\Annotation\Initialize;

#[Dependence(provider: LoggerInterface::class, force: false)]
class Service implements LoggerInterface
{
    #[Initialize]
    public function init(LoggerInterface $logger): void
    {
        // 对象实例化后由容器调用，参数自动注入
    }
}
```

- `#[Dependence]`：扫描时调用 `bind()`（`force=true`）或 `bindIf()`（`force=false`），把当前类绑定到 `provider` 指定的**容器标识**（如接口名），不是 `ServiceProvider` 类名；
- `#[Initialize]`：在解析回调中以优先级 `998` 执行，晚于默认优先级（`999`）的 `#[Inject]` / `#[Value]` 回调；
- `#[Value]`（配置注入）来自 `larmias/config` 组件，同样基于 `resolving()` 回调。

## 容器回调

```php
$container->resolving(function ($object, $container) {
    // 全局回调，优先级 999
});

$container->resolving(Service::class, function ($service, $container) {
    // 仅解析 Service 时触发
}, priority: 100);
```

签名：`resolving(string|Closure $abstract, ?Closure $callback = null, int $priority = 999)`。

- 全局回调注册在内部键 `*`，类专属回调按**归一化后的标识**注册；
- `invokeAfter()` 先执行全局回调再执行类专属回调，各自按 `priority` **降序**排列（数值越大越先执行）；
- 回调只在真正创建对象时触发，命中实例缓存时不会触发；
- `#[Inject]`、`#[Initialize]`、`#[Value]` 都依赖该机制。

## AOP 与代理类

DI 组件提供编译期 AST 织入：为命中切面的类生成代理文件，并通过 Composer classmap 让容器解析到代理类。

### 配置

执行 `php bin/larmias vendor:publish` 发布 `config/aop.php`：

```php
return [
    'include_path' => [],        // 扫描目录
    'exclude_path' => [],        // 排除目录
    'runtime_path' => null,      // 默认 sys_get_temp_dir()
    'proxy_class_generate' => true,
    'proxy_class_cache' => false,// true 且 proxyClassMap.php 存在时跳过重新生成
    'annotation_handlers' => [], // 追加注解 => 处理器类名映射
    'check_syntax' => false,     // 扫描前是否检查 PHP 语法
];
```

`ClassScanner` 的两个入口：

| 方法 | 行为 |
| --- | --- |
| `scan()` | 加载已有代理 classmap，扫描 `include_path` 生成类映射，收集并执行注解处理器；`DiServiceProvider::boot()` 调用它 |
| `generateProxyClassMap()` | 重新扫描、生成 `{runtime_path}/proxy/*_Proxy.php` 与 `proxyClassMap.php`；框架 `ServiceDiscover::discover()` 在启动时调用 |

::: warning
`scan()` 自身不会生成代理类。修改切面或目标类后，需重新走服务发现（或手动调用 `generateProxyClassMap()`），并视 `proxy_class_cache` 设置清理 `proxyClassMap.php`。
:::

### 切面定义

```php
use Larmias\Contracts\Aop\AspectInterface;
use Larmias\Contracts\Aop\JoinPointInterface;
use Larmias\Di\Annotation\Aspect;

#[Aspect(classes: [UserService::class, 'App\Service\OrderService::pay'])]
class LogAspect implements AspectInterface
{
    public function process(JoinPointInterface $joinPoint): mixed
    {
        echo "调用前\n";
        $result = $joinPoint->process(); // 执行原方法（或下一个切面）
        echo "调用后\n";
        return $result;
    }
}
```

- `classes` 支持 `类名`（匹配全部方法）与 `类名::方法`；`annotations` 支持注解类名与 `注解类::方法名`，会展开到标注了该注解的类/方法；
- 代理类为除 `__construct` 外的方法插入 `self::__callViaProxy()`，切面通过 `Pipeline` 依次执行；
- 切面实例优先从 `ApplicationContext` 容器解析，未设置时直接 `new`；
- `#[Invoke]` 与 `#[Aspect]` 写法类似，但作用于 `invokeMethod()` 调用链（由 `InvokeResolver` 处理），不覆盖闭包或静态方法调用。

详见[注解 · AOP](./annotation.md#aop-注解)。

## 其他访问方式

```php
// ArrayAccess
$container['service'] = Service::class;
$service = $container['service'];
isset($container['service']);
unset($container['service']);

// 魔术方法（分别委托给 bind / get / has / unbind）
$container->service = Service::class;
$service = $container->service;
isset($container->service);
unset($container->service);

// 迭代与计数：遍历的是实例表
foreach ($container as $name => $instance) {
    echo $name . ': ' . get_class($instance) . PHP_EOL;
}
$count = count($container);
```

## API 速查

| 方法 | 说明 |
| --- | --- |
| `getInstance()` / `setInstance(?ContainerInterface)` | 全局容器单例 |
| `get(string $id): mixed` | PSR-11 入口，等价于 `make($id)` |
| `has(string $id): bool` | 是否存在绑定 |
| `make(string $abstract, array $params = [], bool $newInstance = false): mixed` | 解析实例 |
| `bind(string|array $abstract, mixed $concrete = null, bool $force = true)` | 绑定 |
| `bindIf(string|array $abstract, mixed $concrete = null)` | 未绑定时才绑定 |
| `getAlias(string $abstract): string` | 解析别名链 |
| `exists(string $abstract): bool` | 是否已有实例 |
| `unbind(string $name): bool` | 移除实例 |
| `invoke(mixed $callable, array $params = [], bool $accessible = false): mixed` | 调用 callable |
| `invokeFunction(callable $function, array $params = []): mixed` | 调用闭包/函数 |
| `invokeClass(string $class, array $params = []): object` | 反射实例化 |
| `invokeMethod(string|array $method, array $params = [], bool $accessible = false): mixed` | 调用方法 |
| `resolving(string|Closure $abstract, ?Closure $callback = null, int $priority = 999): void` | 注册解析回调 |
