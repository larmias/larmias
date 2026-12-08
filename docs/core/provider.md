# 服务提供者

服务提供者（`ServiceProvider`）是框架组织启动逻辑的核心机制，负责服务注册、引导启动、命令/进程/监听器注册以及依赖管理。所有内置组件也通过服务提供者接入框架。

## 基本概念

### 作用

服务提供者负责：

1. **注册服务**：在 `register()` 中把服务绑定到容器
2. **启动服务**：在 `boot()` 中执行初始化逻辑（此时所有提供者的 `register()` 已完成）
3. **注册功能**：注册命令、工作进程、事件监听器等
4. **管理依赖**：通过 `depend()` 声明依赖的其他提供者

### 生命周期

1. **构造**：容器实例化提供者，注入 `ContainerInterface`，读取配置、应用对象、服务发现对象；若类存在 `initialize()` 方法则通过容器调用
2. **注册**：调用 `register()`
3. **启动**：所有提供者注册完成后调用 `boot()`
4. **依赖**：`depend()` 返回的提供者由框架保证先注册

服务提供者类继承 `Larmias\Framework\ServiceProvider`。构造时容器会注入以下保护属性：

| 属性 | 类型 | 说明 |
| --- | --- | --- |
| `$container` | `ContainerInterface` | 依赖注入容器 |
| `$config` | `ConfigInterface` | 配置对象 |
| `$app` | `?ApplicationInterface` | 应用对象（容器中存在时注入） |
| `$serviceDiscover` | `?ServiceDiscoverInterface` | 服务发现对象（容器中存在时注入） |

## 基本使用

### 创建服务提供者

```php
namespace App\Providers;

use Larmias\Framework\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->container->bind('app.service', function () {
            return new AppService();
        });
    }

    public function boot(): void
    {
        // 所有服务注册完成后执行
    }
}
```

### 注册服务提供者

三种方式：

```php
// 1. 配置文件 config/app.php
return [
    'providers' => [
        App\Providers\AppServiceProvider::class,
        App\Providers\DatabaseServiceProvider::class,
    ],
];
```

```php
// 2. @Provider 注解（配合类扫描）
use Larmias\Framework\Annotation\Provider;

#[Provider]
class AppServiceProvider extends ServiceProvider {}
```

```php
// 3. Composer 包的 extra.larmias.providers（由服务发现读取）
// composer.json
{
  "extra": {
    "larmias": {
      "providers": ["Vendor\\Package\\PackageServiceProvider"]
    }
  }
}
```

`@Provider` 注解无参数，仅作标记，由 `ServiceDiscover` 在扫描阶段收集到服务提供者列表。

## 核心方法

### register()

注册服务到容器，在所有服务启动前调用。

```php
use Larmias\Framework\ServiceProvider;

class DatabaseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->container->bind(UserRepository::class, function () {
            return new UserRepository(
                $this->container->get('db.connection')
            );
        });
    }
}
```

### boot()

在所有提供者注册完成后调用，适合依赖其他服务的初始化逻辑。

```php
class EventServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->listener([
            UserCreatedListener::class,
            UserDeletedListener::class,
        ]);
    }
}
```

### depend()

声明依赖的服务提供者，框架保证依赖者先注册。

```php
class CacheServiceProvider extends ServiceProvider
{
    public function depend(): array
    {
        return [DatabaseServiceProvider::class];
    }
}
```

### initialize()

构造函数之后由容器通过 `invoke()` 调用（会做参数依赖注入），可用于替代构造逻辑。

```php
class AppServiceProvider extends ServiceProvider
{
    protected function initialize(ConfigInterface $config): void
    {
        // $config 由容器注入
    }
}
```

## 功能方法

### commands()

注册命令行命令，委托给服务发现。

```php
public function register(): void
{
    $this->commands(UserCreateCommand::class);
    $this->commands([
        UserCreateCommand::class,
        UserDeleteCommand::class,
    ]);
}
```

### addProcess()

注册自定义工作进程。

```php
public function register(): void
{
    $this->addProcess(
        WorkerProcess::class,             // 进程类
        'worker',                         // 进程名称
        4,                                // 进程数量
        ['enable_coroutine' => true]      // 进程选项
    );
}
```

方法签名：`addProcess(string $process, ?string $name = null, ?int $num = 1, array $options = [])`。

### listener()

注册事件监听器到服务发现，最终由 `BootServiceProvider` 统一注册到事件分发器。

```php
public function boot(): void
{
    $this->listener([
        UserCreatedListener::class,
        OrderCreatedListener::class => 50,  // 键为类名时可指定优先级
    ]);
}
```

监听器需实现 `Larmias\Event\Contracts\ListenerInterface`。详见[事件](./event.md)。

### publishes()

注册可发布的资源（配置、视图等），配合 `vendor:publish` 命令使用。

```php
public function boot(): void
{
    $this->publishes(static::class, [
        __DIR__ . '/../config/package.php' => config_path('package.php'),
        __DIR__ . '/../views' => resource_path('views/package'),
    ]);
}
```

方法签名：`publishes(string $name, array $paths)`。

### loadViewsFrom()

注册视图命名空间或路径。

```php
public function boot(): void
{
    $this->loadViewsFrom(__DIR__ . '/../views', 'admin');
    // 使用：view('admin::dashboard')
}
```

提供 `$namespace` 时调用视图的 `addNamespace()`，否则调用 `addLocation()`。

### registerClassScanPath()

注册注解类扫描路径，使该路径下的注解被收集。

```php
public function boot(): void
{
    $this->registerClassScanPath([
        app_path('Controllers'),
        app_path('Services'),
    ]);
}
```

底层调用 `ClassScannerInterface::addIncludePath()`。

### addAnnotationHandler()

注册自定义注解处理器。

```php
use App\Annotations\RouteAnnotationHandler;

public function boot(): void
{
    $this->addAnnotationHandler(
        ['Route', 'Get', 'Post'],   // 注解类名数组
        RouteAnnotationHandler::class
    );
}
```

## 服务发现

`Larmias\Framework\ServiceDiscover` 在应用启动阶段扫描注解与 Composer 包元信息，汇总提供者、命令、进程、监听器与注解处理器，生成 `runtime/services.php` 缓存，避免每次启动重复扫描。

它识别的注解包括：

| 注解 | 收集为 |
| --- | --- |
| `#[Provider]`（`Framework\Annotation\Provider`） | 服务提供者 |
| `#[Command]`（`Command\Annotation\Command`） | 命令 |
| `#[Process]`（`Process\Annotation\Process`） | 工作进程 |
| `#[Server]`（`Framework\Annotation\Server`） | 服务器 |
| `#[Listener]`（`Event\Annotation\Listener`） | 事件监听器 |
| `#[AnnotationHandler]`（`Framework\Annotation\AnnotationHandler`） | 注解处理器 |

### @Server 注解

声明一个服务器工作进程，可配置类型、地址、端口、进程数等。

```php
use Larmias\Framework\Annotation\Server;
use Larmias\Engine\Constants\WorkerType;

#[Server(
    type: WorkerType::HTTP_SERVER,
    host: '0.0.0.0',
    port: 9501,
    name: 'http',
    num: 4,
    settings: ['enable_coroutine' => true],
)]
class HttpServer {}
```

| 参数 | 类型 | 默认值 | 说明 |
| --- | --- | --- | --- |
| `type` | `int\|string` | 必填 | 服务器类型 |
| `host` | `?string` | `null` | 监听地址 |
| `port` | `int\|string\|null` | `null` | 监听端口 |
| `name` | `?string` | `null` | 进程名称 |
| `num` | `int\|string\|null` | `null` | 进程数，缺省取 CPU 核数 |
| `settings` | `array` | `[]` | 引擎设置 |
| `enableCoroutine` | `bool\|string\|null` | `null` | 是否启用协程 |
| `enabled` | `bool\|string` | `true` | 是否启用 |

框架会把扫描到的服务器配置合并进引擎配置的 `servers` 中。
