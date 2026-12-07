# 配置

Larmias 提供了灵活的配置管理系统，支持多种配置格式和便捷的配置访问方式。

## 基本使用

### 获取配置值

```php
// 获取配置值
$appName = $config->get('app.name'); // "Larmias"
$debug = $config->get('app.debug'); // true

// 获取嵌套配置
$dbHost = $config->get('database.host'); // "localhost"

// 使用默认值
$timeout = $config->get('app.timeout', 30); // 30

// 获取所有配置
$all = $config->all();
```

### 设置配置值

```php
// 设置单个配置值
$config->set('app.name', 'MyApp');

// 设置嵌套配置值
$config->set('cache.driver', 'redis');

// 批量设置配置
$config->set([
    'app.name' => 'MyApp',
    'app.version' => '2.0.0',
    'cache.driver' => 'redis',
]);
```

### 检查配置是否存在

```php
// 检查配置是否存在
if ($config->has('app.name')) {
    // 配置存在
}

if ($config->has('database.password')) {
    // 嵌套配置存在
}
```

### 数组配置操作

```php
// 向数组配置追加值
$config->push('app.providers', 'App\\Providers\\AuthServiceProvider');

// 获取数组配置
$providers = $config->get('app.providers', []);
```

## 加载配置文件

### 加载 PHP 配置文件

```php
// 加载配置文件
$config->load('/path/to/config/app.php');

// 加载并指定键名
$config->load('/path/to/config/database.php', 'db');
```

### 加载 JSON 配置文件

```php
// 加载 JSON 配置文件
$config->load('/path/to/config/settings.json');
```

### 加载 YAML 配置文件

```php
// 加载 YAML 配置文件
$config->load('/path/to/config/app.yaml');
```

### 加载 INI 配置文件

```php
// 加载 INI 配置文件
$config->load('/path/to/config/settings.ini');
```

## 数组访问

```php
// 获取配置值
$appName = $config['app.name'];

// 设置配置值
$config['app.name'] = 'MyApp';

// 检查配置是否存在
if (isset($config['app.name'])) {
    // 配置存在
}

// 删除配置
unset($config['app.name']);
```

## 配置注解

### @Value 注解

使用 `@Value` 注解将配置值注入到类的属性中。

```php
use Larmias\Config\Annotation\Value;

class AppConfig
{
    #[Value('app.name')]
    private string $appName;

    #[Value('app.debug')]
    private bool $debug;

    #[Value('app.timeout', 30)]
    private int $timeout;

    #[Value('app.features')]
    private array $features;

    public function getAppName(): string
    {
        return $this->appName;
    }

    public function isDebug(): bool
    {
        return $this->debug;
    }

    public function getTimeout(): int
    {
        return $this->timeout;
    }

    public function getFeatures(): array
    {
        return $this->features;
    }
}
```

## 全局配置函数

### config() 函数

使用 `config()` 函数方便地访问配置。

```php
// 获取配置值
$appName = config('app.name');
$debug = config('app.debug');

// 使用默认值
$timeout = config('app.timeout', 30);

// 检查配置是否存在
if (config('?app.name')) {
    // 配置存在
}

// 设置配置值
config(['app.name' => 'MyApp']);

// 获取配置实例
$configInstance = config();
```

## 配置文件示例

### PHP 配置文件示例

```php
<?php
// config/app.php

return [
    'name' => 'Larmias',
    'version' => '1.0.0',
    'debug' => env('APP_DEBUG', false),
    'timezone' => 'Asia/Shanghai',
    'providers' => [
        App\Providers\AppServiceProvider::class,
        App\Providers\AuthServiceProvider::class,
    ],
    'aliases' => [
        'App' => Illuminate\Support\Facades\App::class,
        'Config' => Illuminate\Support\Facades\Config::class,
    ],
];
```

### JSON 配置文件示例

```json
{
  "app": {
    "name": "Larmias",
    "version": "1.0.0",
    "debug": false
  },
  "database": {
    "host": "localhost",
    "port": 3306,
    "username": "root",
    "password": "password"
  }
}
```

### YAML 配置文件示例

```yaml
app:
  name: Larmias
  version: 1.0.0
  debug: false
  timezone: Asia/Shanghai

database:
  host: localhost
  port: 3306
  username: root
  password: password
```

### INI 配置文件示例

```ini
[app]
name = "Larmias"
version = "1.0.0"
debug = false

[database]
host = "localhost"
port = 3306
username = "root"
password = "password"
```

## 环境变量

### 使用环境变量

```php
// 在配置文件中使用环境变量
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

### .env 文件示例

```ini
APP_NAME=Larmias
APP_DEBUG=true
APP_URL=http://localhost

DB_HOST=localhost
DB_PORT=3306
DB_USERNAME=root
DB_PASSWORD=password
```
