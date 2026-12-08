# 容器

Larmias 提供了一个依赖注入容器（`Larmias\Di\Container`），用于管理类的依赖关系和生命周期。容器实现了 `ContainerInterface`、`ArrayAccess`、`IteratorAggregate` 和 `Countable`。

## 基本使用

### 获取容器实例

```php
use Larmias\Di\Container;

// 获取容器单例（不存在时自动创建）
$container = Container::getInstance();

// 或创建新实例，并设为全局单例
$container = new Container();
Container::setInstance($container);
```

应用上下文中也绑定了容器接口：

```php
use Larmias\Contracts\ContainerInterface;
use function Larmias\Framework\app;

$container = app()->getContainer();              // 应用容器
$container = Container::getInstance();           // Di 容器单例
```

### 绑定类到容器

```php
// 绑定接口到实现
$container->bind(InterfaceName::class, ConcreteClass::class);

// 绑定闭包（工厂）到容器
$container->bind('service', function ($container) {
    return new Service();
});

// 绑定实例到容器
$container->bind('service', new Service());

// 批量绑定
$container->bind([
    'service1' => Service1::class,
    'service2' => Service2::class,
]);
```

`bind()` 完整签名：`bind(string|array $abstract, mixed $concrete = null, bool $force = true)`：

- `$concrete` 省略时使用 `$abstract` 自身；
- `$force = false` 时仅在尚未绑定时生效（等价于 `bindIf()`）；
- 绑定对象实例时直接存入实例表，绑定类名/闭包时存入绑定表。

```php
// 仅当未绑定时才注册，避免覆盖已有绑定
$container->bindIf(LoggerInterface::class, FileLogger::class);
```

### 从容器解析实例

```php
// 解析类实例（get() 内部调用 make()）
$service = $container->get(Service::class);

// 使用 make 方法，可以传递构造参数
$service = $container->make(Service::class, ['param1', 'param2']);

// 每次都创建新实例
$newService = $container->make(Service::class, [], true);
```

`make()` 解析时会先检查实例缓存，再执行绑定闭包或反射实例化，最后触发解析回调。若类上有 `#[Scope]` 注解，会以注解声明的类型决定最终是否缓存（原型始终不缓存，单例始终缓存）。

### 检查绑定是否存在

```php
// 检查是否存在绑定（包括类、闭包、别名）
if ($container->has('service')) {
    // 服务已绑定
}

// 检查是否已有解析出的实例
if ($container->exists('service')) {
    // 实例已存在
}
```

::: tip
`has()` 检查绑定表，`exists()` 检查实例表。已解析过的服务通常两者都为 `true`；仅注册未解析的服务只有 `has()` 为 `true`。
:::

### 解绑服务

```php
// 解绑服务
$container->unbind('service');
```

## 作用域

作用域通过 `#[Scope]` 注解声明，可用于类或属性。

```php
use Larmias\Di\Annotation\Scope;

#[Scope(Scope::SINGLETON)]
class SingletonService
{
    // 每次从容器获取的都是同一个实例
}

#[Scope(Scope::PROTOTYPE)]
class PrototypeService
{
    // 每次从容器获取都会创建新实例
}
```

| 常量 | 值 | 说明 |
| --- | --- | --- |
| `Scope::SINGLETON` | `singleton` | 单例，缓存实例 |
| `Scope::PROTOTYPE` | `prototype` | 原型，每次新建 |

`Scope` 构造参数默认是 `Scope::PROTOTYPE`。未标注 `#[Scope]` 的类，其行为由 `make()` 的 `$newInstance` 参数决定（默认缓存为单例）。详见[注解 · @Scope](./annotation.md#scope)。

## 依赖注入

### 构造函数注入

```php
class Service
{
    public function __construct(
        private Dependency $dependency
    ) {}
}

// 容器会自动解析并注入 Dependency
$service = $container->make(Service::class);
```

### 属性注入

```php
use Larmias\Di\Annotation\Inject;

class Controller
{
    #[Inject]
    private Service $service;
    
    #[Inject('custom.service')]
    private Service $customService;
    
    #[Inject(args: ['param1', 'param2'])]
    private Service $serviceWithArgs;
}
```

## 方法调用

### 调用函数或闭包

```php
$result = $container->invoke(function (Service $service) {
    return $service->doSomething();
});
```

### 调用类方法

```php
$result = $container->invoke([Service::class, 'methodName']);

$result = $container->invoke([$serviceInstance, 'methodName']);
```

### 调用类方法并传递参数

```php
$result = $container->invoke([Service::class, 'methodName'], ['param1', 'param2']);
```

## 容器回调

`resolving()` 在对象实例化后、返回前触发，签名为 `resolving(string|Closure $abstract, ?Closure $callback = null, int $priority = 999)`。优先级数值越大越先执行。

```php
// 注册全局回调
$container->resolving(function ($object, $container) {
    // 每次解析实例时都会调用
});

// 注册特定类的回调
$container->resolving(Service::class, function ($service, $container) {
    // 只有解析 Service 类时才会调用
});

// 带优先级的回调
$container->resolving(Service::class, function ($service, $container) {
    // 优先级越高，越先执行
}, 100);
```

`@Inject`（依赖注入）、`@Value`（配置注入）等能力都基于该回调实现。

## 数组访问

```php
// 设置绑定
$container['service'] = Service::class;

// 获取实例
$service = $container['service'];

// 检查是否存在
isset($container['service']);

// 解绑
unset($container['service']);
```

## 魔术方法

```php
// 设置绑定
$container->service = Service::class;

// 获取实例
$service = $container->service;

// 检查是否存在
isset($container->service);

// 解绑
unset($container->service);
```

## 容器迭代

```php
// 遍历容器中的所有实例
foreach ($container as $name => $instance) {
    echo $name . ': ' . get_class($instance);
}

// 获取容器中的实例数量
$count = count($container);
```