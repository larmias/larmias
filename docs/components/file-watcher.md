# 文件监听

文件监听组件（`larmias/file-watcher`）按固定间隔扫描指定路径，报告文件的新建、内容变更与删除事件。

## 安装

```bash
composer require larmias/file-watcher
```

服务提供者自动注册，绑定 `FileWatcherInterface` → `Watcher`。组件依赖 `symfony/finder`。

## 基本使用

```php
use Larmias\Contracts\FileWatcherInterface;
use Larmias\FileWatcher\Driver\Scan;

/** @var FileWatcherInterface $watcher */
$watcher = $container->make(FileWatcherInterface::class, [
    'config' => [
        'driver' => Scan::class,
        'includes' => [app_path('Controller')],
        'excludes' => ['Ignore'],
        'scan_interval_time' => 2000,
    ],
]);

$watcher->include(app_path('Service'));
$watcher->exclude('Cache');

$watcher->watch(function (string $path, int $event) {
    // 处理事件
});
```

回调签名为 `function (string $path, int $event): void`：

| 常量 | 值 | 说明 |
| --- | --- | --- |
| `FileWatcherInterface::EVENT_CREATE` | `1` | 新建文件 |
| `FileWatcherInterface::EVENT_UPDATE` | `2` | 文件内容变化 |
| `FileWatcherInterface::EVENT_DELETE` | `3` | 文件删除 |

`include()` / `exclude()` 接受字符串或数组，可链式调用，但**必须在 `watch()` 之前调用**。`watch()` 注册周期定时器后返回，回调在每轮扫描后触发；组件未提供停止监听的方法。

## 配置项

| 键 | 默认值 | 说明 |
| --- | --- | --- |
| `driver` | `Larmias\FileWatcher\Driver\Scan::class` | 监听驱动类名 |
| `includes` | `[]` | 初始监听路径（文件 / 目录） |
| `excludes` | `[]` | 初始排除路径 |
| `scan_interval_time` | `2000` | `Scan` 驱动的扫描间隔（毫秒） |

::: warning 配置值不能是闭包
`includes` 直接作为数组使用，传入闭包会抛 `TypeError: Cannot assign Closure to property ...::$includes of type array`。
:::

::: warning 驱动实例复用
同一容器中多次创建 `Watcher` 时，容器复用同一个驱动实例，首次创建时的配置生效。后续 `Watcher` 传入的 `includes`、`excludes`、`scan_interval_time` 不会覆盖已有配置；需要不同配置时使用不同的驱动类。
:::

## Scan 驱动

`Scan` 是内置驱动，按 `scan_interval_time` 周期扫描文件并比较内容 md5，不是实时通知。

- `includes` 中的目录作为搜索根；文件路径按其所在目录搜索、以文件名为过滤条件。
- 至少需要一个存在的搜索目录，否则 `watch()` 抛 `LogicException: You must call one of in() or append() methods before iterating over a Finder.`。
- `excludes` 填写**相对搜索根的目录名**（如 `sub`）；绝对路径或文件名不会生效。
- 首次扫描建立快照，之后每轮上报新建、内容变化与删除事件。
- 同时包含目录与具体文件时，文件名过滤条件作用于所有搜索根，可能匹配到其他目录下的同名文件。
- `watch()` 之后再调用 `include()` / `exclude()` 不会改变已建立的搜索范围。

## 运行容器热更新

`WorkerHotUpdateProcess` 是引擎提供的 `OnWorkerStartInterface` 实现，读取 worker 的 `settings.hotUpdate` 配置，在文件变化时调用 `$worker->getKernel()->reload()`：

```php
'settings' => [
    'hotUpdate' => [
        'enabled' => true,
        'driver' => \Larmias\FileWatcher\Driver\Scan::class,
        'scan_interval_time' => 2000,
        'includes' => [app_path('Controller')],
        'excludes' => [],
    ],
],
```

::: warning 需要显式注册回调
`WorkerHotUpdateProcess` 不会随 `hotUpdate` 配置自动注册，还需把它绑定为 worker 的启动回调：

```php
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Process\WorkerHotUpdateProcess;

'callbacks' => [
    Event::ON_WORKER_START => [WorkerHotUpdateProcess::class, 'onWorkerStart'],
],
```
:::

- `enabled` 默认 `false`；`MODE_WORKER` 下强制关闭（该模式不支持 `reload()`）。
- 新建、修改、删除事件都会触发 `reload()`。

## 自定义驱动

继承 `AbstractDriver` 并实现 `watch(callable $callback): void`：

```php
use Larmias\FileWatcher\Driver\AbstractDriver;

class InotifyDriver extends AbstractDriver
{
    public function watch(callable $callback): void
    {
        // 使用 $this->includes / $this->excludes / $this->config
    }
}
```

驱动可使用 `$this->container` 解析依赖；若定义 `initialize()`，构造阶段会由容器调用，可声明依赖参数（如 `Scan::initialize(TimerInterface $timer)`）。

```php
$watcher = $container->make(FileWatcherInterface::class, [
    'config' => ['driver' => InotifyDriver::class],
]);
```
