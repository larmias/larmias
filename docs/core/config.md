# 配置

Larmias 的配置系统由 `Larmias\Config\Config` 提供，基于点号分隔的键路径访问嵌套数组，支持 PHP / JSON / YAML / INI 文件加载，并提供 `config()` 辅助函数与 `#[Value]` 属性注入。

## 安装与服务注册

```bash
composer require larmias/config
```

`ConfigServiceProvider` 在 `register()` 中检查容器是否已绑定 `AnnotationInterface`，若已绑定则注册 `#[Value]` → `ValueAnnotationHandler` 的映射；因此 `#[Value]` 依赖 `larmias/di` 的类扫描机制，详见[注解 · @Value](./annotation.md#value)。

框架应用会在 `Application` 构造时把 `ConfigInterface` 绑定到 `Larmias\Config\Config`，应用初始化阶段自动加载配置目录；`BootServiceProvider` 通过 `vendor:publish` 发布 `config/app.php` 与 `config/process.php` 模板。

## 应用配置加载

```text
Application::discover()
  └─ 加载项目根目录 .env（存在时）

Application::initialize()
  └─ loadConfig()
       ├─ Finder 扫描 config 目录第一层的 .php 文件
       └─ Config::load(文件) → 以文件名为键写入配置
  └─ dependencies 容器绑定
  └─ date_default_timezone_set(config('app.default_timezone', 'Asia/Shanghai'))
```

要点：

- 默认配置目录为 `{rootPath}/config`，可通过 `Application::setConfigPath()` 修改；配置扩展名默认为 `php`，由 `setConfigExt()` 修改。
- 只加载配置目录**第一层**文件，子目录中的配置不会被自动加载。
- 文件名即配置键，例如 `config/database.php` 的内容可通过 `config('database')` 或 `config('database.connections')` 访问。
- `config/engine.php` 虽会被载入 Config，但引擎启动时 `Application::getEngineConfig()` 是**直接读取该文件**（并与服务发现结果合并），不走 Config 实例；详见[运行容器 · 配置来源](./engine.md#配置来源)。
- `app.php` 模板中的 `providers` 由 `Application::getBootProviders()` 读取，`default_timezone` 在初始化时用于设置时区。

模板内容（`vendor/larmias/framework/publish/app.php`）：

```php
use function Larmias\Support\env;

return [
    'debug' => env('APP_DEBUG', false),
    'default_timezone' => 'Asia/Shanghai',
    'providers' => [],
];
```

## 基本使用

配置项通常为嵌套数组，通过点号 `.` 访问层级。

```php
use Larmias\Contracts\ConfigInterface;

/** @var ConfigInterface $config */
$config = $container->get(ConfigInterface::class);

$appName = $config->get('app.name');        // "Larmias"
$debug = $config->get('app.debug');         // true
$app = $config->get('app');                 // 整个子数组
$timeout = $config->get('app.timeout', 30); // 默认值
$all = $config->get();                      // 不传 key 返回全部
$all = $config->all();
```

### 设置配置值

```php
$config->set('app.name', 'MyApp');
$config->set('cache.driver', 'redis');

// 批量设置：键为点号路径
$config->set([
    'app.name' => 'MyApp',
    'app.version' => '2.0.0',
    'cache.driver' => 'redis',
]);
```

`set()` 返回修改后的**完整配置数组**。设置为 `null` 的值仍会被记录，`has()` 返回 `true`。

### 检查存在与删除

```php
$config->has('app.name');  // 基于点号路径，嵌套层级同样有效
unset($config['app.name']); // 底层调用 Arr::forget()
```

### 数组追加

```php
$config->push('app.providers', 'App\\Providers\\AuthServiceProvider');
```

::: warning
`push()` 先读取原值再执行 `$array[] = $value`。若原值是字符串、数字等非数组标量，会抛出 `Error: [] operator not supported for strings`，并不会自动替换为数组。仅当键不存在（默认 `[]`）或原值本就是数组时才安全。
:::

## 加载配置文件

`load()` 根据扩展名解析文件，并把结果写入以**文件名**为键的配置项（第二个参数可覆盖键名）。

```php
$config->load('/path/to/config/app.php');            // 写入键 "app"
$config->load('/path/to/config/database.php', 'db'); // 写入键 "db"
```

| 扩展名 | 解析方式 | 失败/异常行为 |
| --- | --- | --- |
| `php` | `include $file` 的返回值 | 返回值未必是数组，需保证配置文件 `return` 数组 |
| `json` | `json_decode(file_get_contents($file), true)` | 非法 JSON 得到 `null`，该配置键被写为 `null`（**不是空数组**） |
| `ini` | `parse_ini_file($file, true, INI_SCANNER_TYPED)` | 返回 `false` 时归一为 `[]` |
| `yml` / `yaml` | `yaml_parse_file()` | 未安装 YAML 扩展时写入 `[]`；扩展存在但解析失败时写入 `false` |

其他扩展名写入空数组。`load()` 返回设置后的完整配置数组。

## 数组访问

`Config` 实现了 `ArrayAccess`，下标同样使用点号路径：

```php
$appName = $config['app.name'];
$config['app.name'] = 'MyApp';
isset($config['app.name']);
unset($config['app.name']);
```

## 全局配置函数

`config()` 定义在 `Larmias\Config` 命名空间，依赖应用上下文中已设置容器。

```php
use function Larmias\Config\config;

$config = config();                       // 无参数返回 ConfigInterface
$appName = config('app.name');
$timeout = config('app.timeout', 30);     // 第二个参数作为默认值
config(['app.name' => 'MyApp']);           // 数组参数批量设置
```

函数行为：

- 无参数（且未传默认值）时返回 `ConfigInterface` 实例；
- 第一个参数为数组时调用 `$config->set($key)`，返回完整配置数组；
- 第一个参数以 `?` 开头时走 `has()` 分支；
- 否则调用 `$config->get($key, $value)`。

缺少应用上下文容器或容器未绑定 `ConfigInterface` 时抛 `RuntimeException`。

::: warning `config('?key')` 当前实现有缺陷
源码在 `?` 分支直接调用 `$config->has($key)`，**没有去掉 `?` 前缀**，因此 `config('?app.name')` 检查的是字面量 `?app.name`，即使 `app.name` 存在也返回 `false`。需要判断存在性请直接调用 `$config->has('app.name')`。
:::

## 配置注解

### @Value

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

构造签名：`__construct(public ?string $key = null, public mixed $default = null)`。处理器内部调用 `$config->get($key, $default)`，赋值通过反射完成（可写入私有属性）。注解生效前提是类扫描已注册该处理器，详见[注解 · @Value](./annotation.md#value)。

## 环境变量

使用 `Larmias\Support\env()` 读取环境变量，常用于配置文件中为配置项提供默认值。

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
    ],
];
```

`env()` 有两条读取路径：

| 条件 | 行为 |
| --- | --- |
| 应用上下文中绑定了 `DotEnvInterface` | 调用 `DotEnv::get()`：`true` / `on` → `true`，`false` / `off` → `false`，`null` → `null`；其余值（含 `empty`）原样返回 |
| 未绑定 `DotEnvInterface` | 直接 `getenv()`：`true` / `(true)` → `true`，`false` / `(false)` → `false`，`empty` / `(empty)` → `''`，`null` / `(null)` → `null`，双引号包裹时去掉引号；其余原样返回 |

::: warning 数字不会自动转换
`DB_PORT=3306` 经 `env()` 读取后仍是**字符串** `"3306"`，两条路径都不做数字转换。若要整数请在配置中显式 `(int) env('DB_PORT', 3306)`。
:::

### .env 文件

`Application::discover()` 在项目根目录存在 `.env` 时调用 `DotEnv::load()`；加载后变量同时写入 `putenv()` 与 `$_ENV`。

```ini
APP_NAME=Larmias
APP_DEBUG=true
APP_URL=http://localhost

DB_HOST=localhost
DB_PORT=3306
DB_USERNAME=root
DB_PASSWORD=password
```

`.env` 解析细节：

- 忽略空行与 `#` 开头的注释行；
- 支持 `export KEY=value`、`KEY="带空格的值"`、行尾 ` # 注释`；未加引号的值包含空格会抛 `InvalidArgumentException`；
- 支持 `${OTHER_VAR}` 形式的嵌套变量引用；
- 同名环境变量已存在时，`.env` 的 `load()` 会覆盖 `putenv()` 与 `$_ENV` 中的值。

### 配置模板变量

框架配置与引擎配置支持 `{key}` 占位符替换，由 `Application::parseSetConfigVar()` 处理：先查引擎 `settings` 中同名键，找不到则从 `DotEnvInterface` 读取。常见于服务发现生成的 server / process 配置，详见[运行容器 · 配置来源](./engine.md#配置来源)。

## API 速查

| 方法 | 说明 |
| --- | --- |
| `load(string $file, ?string $key = null): array` | 加载文件，默认以文件名为键，返回完整配置 |
| `get(?string $key = null, mixed $default = null): mixed` | 点号路径取值，无 key 返回全部 |
| `set(string|array $key, mixed $value = null): array` | 设置单值或批量设置，返回完整配置 |
| `has(string $key): bool` | 点号路径存在性判断（`null` 值也算存在） |
| `push(string $key, mixed $value): array` | 向数组末尾追加，返回完整配置 |
| `all(): array` | 返回全部配置 |
| `config(mixed $key = null, mixed $value = null): mixed` | 全局辅助函数 |
| `env(string $name, mixed $default = null): mixed` | 读取环境变量（全局辅助函数，`Larmias\Support` 命名空间） |
