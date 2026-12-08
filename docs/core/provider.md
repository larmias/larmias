# 服务提供者

服务提供者（`ServiceProvider`）是框架组织启动逻辑的核心机制，负责服务注册、引导启动、命令/进程/监听器注册以及依赖排序。所有内置组件也通过服务提供者接入框架。

## 基本概念

服务提供者实现 `Larmias\Contracts\ServiceProviderInterface`（`register()` / `boot()`）与 `ServiceProviderDependInterface`（`depend()`），通常继承 `Larmias\Framework\ServiceProvider`：

| 方法 | 时机 | 用途 |
| --- | --- | --- |
| `register()` | 所有 `boot()` 之前 | 只做容器绑定，避免依赖其他服务已初始化 |
| `boot()` | 所有 `register()` 完成之后 | 使用已注册服务执行初始化、注册监听器与发布资源 |
| `depend()` | 启动排序阶段读取 | 声明依赖的其他提供者，形成拓扑排序 |
| `initialize()` | 构造过程中 | 容器注入的初始化逻辑，见下方注意事项 |

### 构造阶段

`ServiceProvider::__construct()` 依次执行：

1. 容器注入 `ContainerInterface`；
2. 通过 `get(ConfigInterface::class)` 取得 `$config`；
3. 若子类存在 `initialize()`，用容器 `invoke()` 调用（支持参数注入）；
4. 若容器绑定了 `ApplicationInterface`，注入 `$app`；
5. 若容器绑定了 `ServiceDiscoverInterface`，注入 `$serviceDiscover`。

| 属性 | 类型 | 说明 |
| --- | --- | --- |
| `$container` | `ContainerInterface` | 依赖注入容器 |
| `$config` | `ConfigInterface` | 配置对象，构造时必然解析 |
| `$app` | `?ApplicationInterface` | 应用对象，容器中存在时注入 |
| `$serviceDiscover` | `?ServiceDiscoverInterface` | 服务发现对象，容器中存在时注入 |

::: warning `initialize()` 的可见性
`initialize()` 在 `$app` 和 `$serviceDiscover` 赋值**之前**调用，因此其中不能依赖 `$this->app` / `$this->serviceDiscover`；需要它们时请在 `register()` 或 `boot()` 中使用。
:::

### 启动流程

```text
Application::run()
  └─ ServiceDiscover::discover()               // 首次启动在子进程完成扫描
       ├─ 读取 composer extra.larmias.providers
       ├─ Application::initialize()            // 加载配置、注册服务提供者
       ├─ 收集注解 → runtime/services.php
       └─ 生成 AOP 代理类映射
  └─ ConsoleApplication::run()
       └─ 命令执行 → Application::boot()
            ├─ getBootProviders()              // Composer + config/app.php + 服务发现
            ├─ sortBootProviders()             // depend() 拓扑排序，检测循环依赖
            ├─ 依次 register()
            ├─ 依次 boot()
            └─ 派发 BootApplication 事件
```

`depend()` 声明的依赖在所有提供者中是按拓扑序排列的，**注册与启动两个阶段都遵守该顺序**；存在循环依赖或依赖了未注册的提供者时，抛 `RuntimeException`。

## 创建服务提供者

```php
namespace App\Providers;

use Larmias\Framework\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->container->bind('app.service', fn() => new AppService());
    }

    public function boot(): void
    {
        // 所有服务注册完成后执行
    }
}
```

依赖声明与初始化方法：

```php
use Larmias\Contracts\ConfigInterface;

class CacheServiceProvider extends ServiceProvider
{
    public function depend(): array
    {
        return [DatabaseServiceProvider::class];
    }

    protected function initialize(ConfigInterface $config): void
    {
        // 构造阶段由容器注入 $config
    }
}
```

## 注册服务提供者

三种来源会合并到 `Application::getBootProviders()`：

```php
// 1. 配置文件 config/app.php（由 vendor:publish 生成模板）
return [
    'providers' => [
        App\Providers\AppServiceProvider::class,
    ],
];
```

```php
// 2. #[Provider] 注解（由服务发现收集）
use Larmias\Framework\Annotation\Provider;

#[Provider]
class AnnotatedServiceProvider extends ServiceProvider {}
```

```php
// 3. Composer 包的 extra.larmias.providers（由服务发现读取 installed.json）
{
  "extra": {
    "larmias": {
      "providers": ["Vendor\\Package\\PackageServiceProvider"]
    }
  }
}
```

- `#[Provider]` 无参数，仅作标记；服务发现收集到的提供者会进入启动列表，与其他来源一起参与排序。
- 合并顺序为 **Composer 提供者 → `config/app.php` → 服务发现结果**；同名类后续覆盖前序，`optimize()` 按类名去重保留最后一个。
- 框架自身的 `BootServiceProvider` 通过 `larmias/framework` 的 `extra.larmias.providers` 注册，负责内置命令、注解处理器、发布模板与监听器装配。

## 功能方法

这些方法都在 `ServiceProvider` 基类中提供：`commands()` / `addProcess()` / `listener()` 依赖 `$serviceDiscover`（缺失时静默跳过），其余方法会从容器解析发布器、视图、扫描器或注解服务。

### commands()

```php
public function register(): void
{
    $this->commands(UserCreateCommand::class);
    $this->commands([UserCreateCommand::class, UserDeleteCommand::class]);
}
```

委托给 `ServiceDiscover::commands()`，命令类通常用 `#[Command]` 注解标记；服务发现结果中的命令会注册到控制台应用。

### addProcess()

```php
public function register(): void
{
    $this->addProcess(
        WorkerProcess::class,        // 进程类
        'worker',                    // 名称
        4,                           // 进程数
        ['enable_coroutine' => true] // 其他选项
    );
}
```

签名：`addProcess(string $process, ?string $name = null, ?int $num = 1, array $options = [])`。`name` 与 `num` 会写入 `options`，最终由服务发现合并进引擎的 `workers` 配置，等价于 `#[Process]` 注解。

### listener()

```php
public function boot(): void
{
    $this->listener([
        UserCreatedListener::class,
        OrderCreatedListener::class => 50, // 键为类名时可指定优先级
    ]);
}
```

注册到服务发现的 `SERVICE_LISTENER`。`BootServiceProvider::boot()` 会把 `config/listeners.php`、应用发现配置与此处的监听器合并，通过 `ListenerProviderFactory::register()` 注册到事件分发器；整数索引的条目默认优先级为 `1`。详见[事件](./event.md)。

### publishes()

```php
public function boot(): void
{
    $this->publishes(static::class, [
        __DIR__ . '/../config/package.php' => config_path('package.php'),
        __DIR__ . '/../views' => resource_path('views/package'),
    ]);
}
```

签名：`publishes(string $name, array $paths)`，`$paths` 为 `源文件/目录 => 目标路径`。命令用法：

```bash
php bin/larmias vendor:publish              # 发布全部
php bin/larmias vendor:publish -p "App\Providers\AppServiceProvider"
php bin/larmias vendor:publish -f           # 覆盖已存在文件
```

- 第一个参数通常用 `static::class` 作为资源组名，对应 `-p/--provider`；
- 文件已存在且未指定 `-f` 时跳过；目录会递归复制；
- 目标目录不存在时自动创建（权限 `0755`）。

### loadViewsFrom()

```php
public function boot(): void
{
    $this->loadViewsFrom(__DIR__ . '/../views', 'admin');
    // 使用：view('admin::dashboard')
}
```

提供 `$namespace` 时调用 `ViewInterface::addNamespace()`，否则调用 `addLocation()`。容器中未绑定 `ViewInterface` 时会抛异常。

### registerClassScanPath() / addAnnotationHandler()

```php
public function boot(): void
{
    $this->registerClassScanPath([app_path('Controllers'), app_path('Services')]);

    $this->addAnnotationHandler(
        [\App\Annotations\Route::class],
        \App\Annotations\RouteAnnotationHandler::class
    );
}
```

- `registerClassScanPath()` 调用 `ClassScannerInterface::addIncludePath()`；
- `addAnnotationHandler()` 调用 `AnnotationInterface::addHandler()`，注解与处理器一一对应；
- 扫描与处理器执行发生在服务发现阶段，而不是提供者启动时，因此这里注册的处理器对**后续扫描**生效。

::: tip
`commands()`、`addProcess()`、`listener()` 内部使用 `$this->serviceDiscover?->...`，若容器中没有服务发现对象则为静默空操作，不会抛错。
:::

## 服务发现

`Larmias\Framework\ServiceDiscover` 扫描注解与 Composer 包元信息，汇总提供者、命令、进程、监听器与注解处理器，生成 `runtime/services.php` 缓存，避免每次启动重复扫描。

### 发现流程

1. `ScanHandlerFactory` 根据是否加载 `pcntl` 选择 `PcntlScanHandler` 或 `ProcScanHandler`；
2. 子进程中 `isScanned() === false`，执行 `handle()`：读取 `installed.json` 与 `LARMIAS_COMPOSER_FILE` → 应用初始化 → 收集注解 → 写 `runtime/services.php` → 生成 AOP 代理；
3. 父进程拿到扫描结果后继续运行应用命令；运行时注册的服务会与 `services.php` 缓存合并（运行时优先）。

::: warning
修改注解后如果 `runtime/services.php` 未更新，需要清理该文件（或 runtime 目录）让下次启动重新发现；AOP 代理还受 `config/aop.php` 的 `proxy_class_cache` 影响。
:::

### 识别的注解

| 注解 | 收集为 |
| --- | --- |
| `#[Provider]`（`Framework\Annotation\Provider`） | 服务提供者 |
| `#[Command]`（`Command\Annotation\Command`） | 命令 |
| `#[Process]`（`Process\Annotation\Process`） | 工作进程 |
| `#[Server]`（`Framework\Annotation\Server`） | 服务器 |
| `#[Listener]`（`Event\Annotation\Listener`） | 事件监听器 |
| `#[AnnotationHandler]`（`Framework\Annotation\AnnotationHandler`） | 注解处理器 |

### @Server 注解

声明一个服务器工作进程，可配置类型、地址、端口和进程数。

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
| `type` | `int\|string` | 必填 | `WorkerType` 常量 |
| `host` | `?string` | `null` | 监听地址 |
| `port` | `int\|string\|null` | `null` | 监听端口 |
| `name` | `?string` | `null` | 进程名称 |
| `num` | `int\|string\|null` | `null` | 进程数，缺省取 CPU 核数 |
| `settings` | `array` | `[]` | 引擎设置 |
| `enableCoroutine` | `bool\|string\|null` | `null` | 是否启用协程 |
| `enabled` | `bool\|string` | `true` | 是否启用 |

框架把扫描到的服务器配置合并进引擎配置的 **`workers`** 数组（不是 `servers`），详见[运行容器](./engine.md#配置来源)。

### @Process 注解

```php
use Larmias\Process\Annotation\Process;

#[Process(name: 'queue', num: 2, timespan: 1000, enabled: true)]
class QueueWorker {}
```

| 参数 | 默认值 | 说明 |
| --- | --- | --- |
| `name` | `null` | 进程名称 |
| `num` | `1` | 进程数 |
| `timespan` | `null` | `process_tick_interval`，毫秒 |
| `enableCoroutine` | `null` | 是否启用协程 |
| `enabled` | `true` | 是否启用 |

## API 速查

| 方法 | 说明 |
| --- | --- |
| `register(): void` | 注册服务到容器 |
| `boot(): void` | 所有提供者注册完成后启动 |
| `depend(): array` | 依赖的提供者类名数组 |
| `commands(string|array $commands): void` | 注册命令 |
| `addProcess(string $process, ?string $name, ?int $num, array $options): void` | 注册工作进程 |
| `listener(string|array $listeners): void` | 注册事件监听器 |
| `publishes(string $name, array $paths): void` | 注册可发布资源 |
| `loadViewsFrom(string $path, ?string $namespace): void` | 注册视图路径/命名空间 |
| `registerClassScanPath(string|array $path): void` | 增加注解扫描路径 |
| `addAnnotationHandler(string|array $annotations, string $handler): void` | 注册注解处理器 |
