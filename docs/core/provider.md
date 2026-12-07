# 服务提供者

服务提供者是框架的核心组件，用于组织应用程序的启动逻辑，包括服务注册、启动、命令注册、进程管理等。

## 基本概念

### 服务提供者作用

服务提供者是应用程序启动的核心机制，负责：

1. **注册服务**：将服务绑定到容器
2. **启动服务**：在所有服务注册后执行初始化逻辑
3. **注册功能**：注册命令、进程、监听器等
4. **管理依赖**：定义服务提供者之间的依赖关系

### 服务提供者生命周期

1. **构造**：创建服务提供者实例
2. **注册**：调用 `register()` 方法注册服务
3. **启动**：调用 `boot()` 方法启动服务
4. **依赖解析**：解析服务提供者之间的依赖

## 基本使用

### 创建服务提供者

```php
namespace App\Providers;

use Larmias\Framework\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * 注册服务
     */
    public function register(): void
    {
        // 注册服务到容器
        $this->container->bind('app.service', function () {
            return new AppService();
        });
    }

    /**
     * 启动服务
     */
    public function boot(): void
    {
        // 启动服务
        echo "AppServiceProvider booted\n";
    }
}
```

### 注册服务提供者

```php
// config/app.php
return [
    'providers' => [
        App\Providers\AppServiceProvider::class,
        App\Providers\DatabaseServiceProvider::class,
        App\Providers\CacheServiceProvider::class,
    ],
];
```

### 使用注解注册服务提供者

```php
namespace App\Providers;

use Larmias\Framework\Annotation\Provider;
use Larmias\Framework\ServiceProvider;

#[Provider]
class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 注册服务
    }
}
```

## 核心方法

### register()

注册服务到容器：

```php
namespace App\Providers;

use Larmias\Framework\ServiceProvider;

class DatabaseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 注册仓库
        $this->container->bind(UserRepository::class, function () {
            return new UserRepository(
                $this->container->get('db.connection')
            );
        });
    }
}
```

### boot()

启动服务，在所有服务注册后执行：

```php
namespace App\Providers;

use Larmias\Framework\ServiceProvider;

class EventServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // 注册事件监听器
        $this->listener([
            UserCreatedListener::class,
            UserDeletedListener::class,
        ]);
    }
}
```

### depend()

定义服务提供者依赖：

```php
namespace App\Providers;

use Larmias\Framework\ServiceProvider;

class CacheServiceProvider extends ServiceProvider
{
    public function depend(): array
    {
        return [
            DatabaseServiceProvider::class,
        ];
    }

    public function register(): void
    {
        // 依赖数据库服务提供者
        $this->container->bind('cache', function () {
            return new Cache(
                $this->container->get('db.connection')
            );
        });
    }
}
```

## 功能方法

### commands()

注册命令行命令：

```php
namespace App\Providers;

use Larmias\Framework\ServiceProvider;
use App\Commands\UserCreateCommand;
use App\Commands\UserDeleteCommand;

class CommandServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 注册单个命令
        $this->commands(UserCreateCommand::class);

        // 注册多个命令
        $this->commands([
            UserCreateCommand::class,
            UserDeleteCommand::class,
        ]);
    }
}
```

### addProcess()

添加进程：

```php
namespace App\Providers;

use Larmias\Framework\ServiceProvider;
use App\Processes\WorkerProcess;

class ProcessServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 添加进程
        $this->addProcess(
            WorkerProcess::class,      // 进程类
            'worker',                  // 进程名称
            4,                         // 进程数量
            ['enable_coroutine' => true] // 进程选项
        );
    }
}
```

### listener()

注册事件监听器：

```php
namespace App\Providers;

use Larmias\Framework\ServiceProvider;
use App\Listeners\UserCreatedListener;
use App\Listeners\UserDeletedListener;

class EventServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // 注册监听器
        $this->listener([
            UserCreatedListener::class,
            UserDeletedListener::class,
        ]);
    }
}
```

### publishes()

发布配置文件和资源：

```php
namespace App\Providers;

use Larmias\Framework\ServiceProvider;

class PackageServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // 发布配置文件
        $this->publishes(static::class, [
            __DIR__ . '/../config/package.php' => config_path('package.php'),
            __DIR__ . '/../views' => resource_path('views/package'),
        ]);
    }
}
```

### loadViewsFrom()

加载视图文件：

```php
namespace App\Providers;

use Larmias\Framework\ServiceProvider;

class ViewServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // 加载视图路径
        $this->loadViewsFrom(
            __DIR__ . '/../views',
            'admin'
        );

        // 使用视图
        // view('admin::dashboard')
    }
}
```

### registerClassScanPath()

注册类扫描路径：

```php
namespace App\Providers;

use Larmias\Framework\ServiceProvider;

class AnnotationServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // 注册类扫描路径
        $this->registerClassScanPath([
            app_path('Controllers'),
            app_path('Models'),
            app_path('Services'),
        ]);
    }
}
```

### addAnnotationHandler()

添加注解处理器：

```php
namespace App\Providers;

use Larmias\Framework\ServiceProvider;
use App\Annotations\RouteAnnotationHandler;
use App\Annotations\InjectAnnotationHandler;

class AnnotationServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // 添加注解处理器
        $this->addAnnotationHandler(
            ['Route', 'Get', 'Post'],
            RouteAnnotationHandler::class
        );

        $this->addAnnotationHandler(
            ['Inject'],
            InjectAnnotationHandler::class
        );
    }
}
```

## 初始化方法

### initialize()

在构造函数后执行的初始化方法：

```php
namespace App\Providers;

use Larmias\Framework\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    protected function initialize(): void
    {
        // 初始化逻辑
        echo "ServiceProvider initialized\n";
    }

    public function register(): void
    {
        // 注册服务
    }
}
```
