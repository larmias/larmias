# 文件监听

文件监听组件基于 Symfony Finder 与定时器，周期性扫描文件并比较内容哈希， detecting 新建、修改、删除事件。运行容器的热更新机制（`WorkerHotUpdateProcess`）即基于它实现。

## 安装

```bash
composer require larmias/file-watcher
```

组件通过 Composer 自动注册 `FileWatcherServiceProvider`，绑定 `FileWatcherInterface` → `Watcher`。依赖 `symfony/finder`。

## 基本使用

```php
use Larmias\Contracts\FileWatcherInterface;

/** @var FileWatcherInterface $watcher */
$watcher = $container->make(FileWatcherInterface::class, [
    'config' => [
        'driver' => \Larmias\FileWatcher\Driver\Scan::class,
        'scan_interval_time' => 2000, // 扫描间隔，毫秒
        'includes' => [
            app_path('Controller'),
        ],
        'excludes' => [
            app_path('Controller/Ignore'),
        ],
    ],
]);

$watcher->include(app_path('Service'));
$watcher->exclude(app_path('Service/Cache'));

$watcher->watch(function (string $path, int $event) {
    // $event 为以下常量之一
});
```

回调参数：

- `string $path`：文件路径；
- `int $event`：事件类型，取自 `FileWatcherInterface`：

| 常量 | 值 | 含义 |
| --- | --- | --- |
| `EVENT_CREATE` | `1` | 新建文件 |
| `EVENT_UPDATE` | `2` | 文件内容变化 |
| `EVENT_DELETE` | `3` | 文件删除 |

## 配置项

`Watcher` 默认配置：

| 键 | 默认 | 说明 |
| --- | --- | --- |
| `driver` | `Larmias\FileWatcher\Driver\Scan::class` | 监听驱动类名 |
| `includes` | `[]` | 初始包含路径（文件/目录） |
| `excludes` | `[]` | 初始排除路径 |
| `scan_interval_time` | `2000` | `Scan` 驱动的扫描间隔（毫秒） |

`Watcher` 通过 `container->make($driver, ['config' => $config])` 创建驱动；配置值可以是闭包（由容器 `invoke()` 求值）。

## Scan 驱动工作原理

`Scan` 是内置驱动，基于定时器轮询而非系统 inotify：

1. 根据 `includes` 构造 Symfony `Finder`：
   - 目录路径 → 作为 `in()` 搜索根目录；
   - 文件路径 → 取其所在目录为搜索根，文件名为 `name()` 过滤条件；
   - `excludes` 传给 `exclude()`；
2. 初次扫描所有文件，记录 `路径 => md5_file(路径)` 的快照；
3. 定时器每 `scan_interval_time` 毫秒重新扫描一次：
   - 新出现路径 → `EVENT_CREATE`；
   - 同路径哈希变化 → `EVENT_UPDATE`；
   - 旧快照有、新快照无 → `EVENT_DELETE`；
4. 用新快照替换旧快照，进入下一轮。

```php
use Larmias\Contracts\FileWatcherInterface;
use function Larmias\Support\println;

$watcher->watch(function (string $path, int $event) {
    match ($event) {
        FileWatcherInterface::EVENT_CREATE => println("created: {$path}"),
        FileWatcherInterface::EVENT_UPDATE => println("updated: {$path}"),
        FileWatcherInterface::EVENT_DELETE => println("deleted: {$path}"),
    };
});
```

::: warning
`Scan` 通过文件内容的 md5 判断变化，依赖定时器轮询，并非实时通知；间隔越短越灵敏，但扫描开销也越大。当前实现中删除事件的回调分支把新建事件反向映射为删除事件，逻辑可能与预期不符，若强依赖删除事件建议自行验证或替换驱动。
:::

## 与运行容器热更新的关系

运行容器中的 `WorkerHotUpdateProcess` 在 worker 启动时读取 worker 的 `hotUpdate` 配置：

```php
// config/engine.php 中 worker 的 settings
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

启用后，监听回调会调用 `$worker->getKernel()->reload()` 重载 worker。

::: warning 与运行模式的冲突
`MODE_WORKER`（单进程协程模式）不支持 `reload()`，`WorkerHotUpdateProcess` 会在该模式下强制关闭热更新（`enabled = false`）。因此热更新只在 `MODE_BASE`（多进程）下可用，详见[运行容器](../core/engine.md#运行模式)。
:::

## 自定义驱动

继承 `AbstractDriver`（实现 `FileWatcherInterface`），至少实现 `watch(callable $callback)`：

```php
use Larmias\Contracts\FileWatcherInterface;
use Larmias\FileWatcher\Driver\AbstractDriver;

class InotifyDriver extends AbstractDriver
{
    public function watch(callable $callback): void
    {
        // $this->includes / $this->excludes / $this->config 可用
    }
}
```

```php
$watcher = $container->make(FileWatcherInterface::class, [
    'config' => ['driver' => InotifyDriver::class],
]);
```

`AbstractDriver` 构造时会自动合并配置、初始化 `includes` / `excludes`，并在子类存在 `initialize()` 方法时通过容器调用（可注入依赖，如 `Scan::initialize(TimerInterface $timer)`）。
