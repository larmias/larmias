# 配置

Larmias 的配置系统由 `Larmias\Config\Config` 提供，基于点号分隔的键路径访问嵌套数组，支持 PHP / JSON / YAML / INI 文件加载，并提供 `config()` 辅助函数。

## 基本使用

配置项通常为嵌套数组，通过点号 `.` 访问层级。

```php
use Larmias\Contracts\ConfigInterface;

/** @var ConfigInterface $config */
$config = $container->get(ConfigInterface::class);

// 获取配置值
$appName = $config->get('app.name');        // "Larmias"
$debug = $config->get('app.debug');         // true

// 获取整个子数组
$app = $config->get('app');                 // ['name' => ..., 'debug' => ...]

// 使用默认值
$timeout = $config->get('app.timeout', 30);

// 不传 key 返回全部配置
$all = $config->get();
$all = $config->all();
```

### 设置配置值

```php
// 设置单个值（支持点号路径）
$config->set('app.name', 'MyApp');
$config->set('cache.driver', 'redis');

// 批量设置：键为点号路径
$config->set([
    'app.name' => 'MyApp',
    'app.version' => '2.0.0',
    'cache.driver' => 'redis',
]);
```

`set()` 返回修改后的完整配置数组。设置为 `null` 的值仍会被记录，`has()` 返回 `true`。

### 检查配置是否存在

```php
if ($config->has('app.name')) {
    // 配置存在
}
```

`has()` 基于点号路径检查，对嵌套层级同样有效。

### 数组追加

```php
// 向数组末尾追加元素，若原值非数组则会被替换为数组
$config->push('app.providers', 'App\\Providers\\AuthServiceProvider');
```

### 删除配置

通过数组访问形式删除：

```php
unset($config['app.name']);
```

## 加载配置文件

`load()` 根据文件扩展名解析内容，并把结果写入以**文件名**为键的配置项（可通过第二个参数覆盖）。

```php
// 加载 config/app.php，结果写入键 "app"
$config->load('/path/to/config/app.php');

// 指定键名，结果写入 "db"
$config->load('/path/to/config/database.php', 'db');
```

支持的格式：

| 扩展名 | 解析方式 |
| --- | --- |
| `php` | `include` 返回数组 |
| `json` | `json_decode(..., true)`，非法 JSON 得到空数组 |
| `ini` | `parse_ini_file($file, true, INI_SCANNER_TYPED)` |
| `yml` / `yaml` | `yaml_parse_file()`，**需安装 YAML 扩展**；未安装时写入空数组 |

其他扩展名会写入空数组。`load()` 返回设置后的完整配置数组。

## 数组访问

`Config` 实现了 `ArrayAccess`，下标同样使用点号路径：

```php
$appName = $config['app.name'];
$config['app.name'] = 'MyApp';
isset($config['app.name']);
unset($config['app.name']);
```

## 配置注解

### @Value 注解

把配置值注入到对象属性，处理器 `ValueAnnotationHandler` 通过容器的 `resolving()` 回调在对象解析时赋值。

```php
use Larmias\Config\Annotation\Value;

class AppConfig
{
    #[Value('app.name')]
    private string $appName;

    #[Value('app.debug')]
    private bool $debug;

    #[Value('app.timeout', 30)]       // 默认值
    private int $timeout;

    #[Value('app.features')]
    private array $features;
}
```

构造签名：`__construct(public ?string $key = null, public mixed $default = null)`。详见[注解 · @Value](./annotation.md#value)。

## 全局配置函数

`config()` 定义在 `Larmias\Config` 命名空间下，依赖应用上下文中已设置容器。

```php
use function Larmias\Config\config;

// 获取配置实例（无参数）
$config = config();

// 获取值
$appName = config('app.name');
$debug = config('app.debug');

// 带默认值
$timeout = config('app.timeout', 30);

// 检查存在：键名以 ? 开头
if (config('?app.name')) {
    // 配置存在
}

// 批量设置
config(['app.name' => 'MyApp']);
```

函数行为：

- 无参数时返回 `ConfigInterface` 实例；
- 第一个参数为数组时调用 `$config->set($key)`；
- 键名以 `?` 开头时调用 `$config->has()`（去掉 `?` 后的路径），返回布尔值；
- 否则调用 `$config->get($key, $value)`，第二个参数作为默认值。

若上下文缺少容器，或容器中未绑定 `ConfigInterface`，会抛出 `RuntimeException`。

## 配置文件示例

框架发布的配置模板见 `vendor/larmias/framework/publish/app.php`：

```php
<?php

use function Larmias\Support\env;

return [
    // 调试模式
    'debug' => env('APP_DEBUG', false),
    // 默认时区
    'default_timezone' => 'Asia/Shanghai',
    // 服务提供者
    'providers' => [],
];
```

其他格式文件示例：

```json
{
  "app": {
    "name": "Larmias",
    "debug": false
  }
}
```

```yaml
app:
  name: Larmias
  debug: false
```

```ini
[app]
name = "Larmias"
debug = false
```

## 环境变量

使用 `Larmias\Support\env()` 读取环境变量，常用于配置文件中为配置项提供默认值。`env()` 返回字符串时会按内容转换为 `true` / `false` / `null` / 数字。

```php
use function Larmias\Support\env;

return [
    'app' => [
        'name' => env('APP_NAME', 'Larmias'),
        'debug' => env('APP_DEBUG', false),
        'url' => env('APP_URL', 'http://localhost'),
    ],
    'database' => [
        'host' => env('DB_HOST', 'localhost'),
        'port' => env('DB_PORT', 3306),
        'username' => env('DB_USERNAME', 'root'),
        'password' => env('DB_PASSWORD', ''),
    ],
];
```

`.env` 文件示例：

```ini
APP_NAME=Larmias
APP_DEBUG=true
APP_URL=http://localhost

DB_HOST=localhost
DB_PORT=3306
DB_USERNAME=root
DB_PASSWORD=password
```
