# 容器

Larmias 提供了一个强大的依赖注入容器，用于管理类的依赖关系和生命周期。

## 基本使用

### 获取容器实例

```php
use Larmias\Di\Container;

// 获取容器单例
$container = Container::getInstance();

// 或者创建新实例
$container = new Container();
```

### 绑定类到容器

```php
// 绑定类到容器
$container->bind(InterfaceName::class, ConcreteClass::class);

// 绑定闭包到容器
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

### 从容器解析实例

```php
// 解析类实例
$service = $container->get(Service::class);

// 使用 make 方法，可以传递参数
$service = $container->make(Service::class, ['param1', 'param2']);

// 每次都创建新实例
$newService = $container->make(Service::class, [], true);
```

### 检查绑定是否存在

```php
// 检查绑定是否存在
if ($container->has('service')) {
    // 服务已绑定
}

// 检查实例是否存在
if ($container->exists('service')) {
    // 实例已存在
}
```

### 解绑服务

```php
// 解绑服务
$container->unbind('service');
```

## 作用域

### 单例作用域

```php
use Larmias\Di\Annotation\Scope;

#[Scope(Scope::SINGLETON)]
class SingletonService
{
    // 每次从容器获取的都是同一个实例
}
```

### 原型作用域

```php
use Larmias\Di\Annotation\Scope;

#[Scope(Scope::PROTOTYPE)]
class PrototypeService
{
    // 每次从容器获取都会创建新实例
}
```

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