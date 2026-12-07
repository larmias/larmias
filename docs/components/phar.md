# 打包组件

打包组件提供了将应用程序打包为 PHAR 文件的功能，支持自定义打包配置、排除文件等。

## 安装与配置

### 安装

```bash
composer require larmias/phar
```

### 配置

在配置文件中设置打包：

```php
// config/phar.php
return [
    // PHAR 文件路径
    'phar_file' => 'build/app-{version}.phar',
    
    // PHAR 别名
    'phar_alias' => 'app.phar',
    
    // 构建目录
    'build_dir' => base_path(),
    
    // 入口文件
    'main_file' => 'bin/app',
    
    // 版本
    'version' => '1.0.0',
    
    // 排除模式
    'exclude_pattern' => '/^((?!vendor\/larmias\/).)*$/',
    
    // 排除文件
    'exclude_files' => [
        'phpunit.xml',
        'phpunit.xml.dist',
        'tests',
        'test',
        '.git',
        '.gitignore',
        '.env',
        '.env.example',
        'composer.json',
        'composer.lock',
        'README.md',
        'CHANGELOG.md',
        'LICENSE',
    ],
];
```

## 基本使用

### 使用命令打包

```bash
php bin/phar build
```

### 使用代码打包

```php
use Larmias\Phar\Builder;

$builder = new Builder([
    'phar_file' => 'build/app.phar',
    'phar_alias' => 'app.phar',
    'build_dir' => base_path(),
    'main_file' => 'bin/app',
]);

$builder->build();
```

## 配置选项

### PHAR 文件路径

```php
// 固定文件名
'phar_file' => 'build/app.phar',

// 使用版本号
'phar_file' => 'build/app-{version}.phar',

// 使用日期
'phar_file' => 'build/app-{date}.phar',

// 自定义路径
'phar_file' => '/path/to/output/app.phar',
```

### 构建目录

```php
// 项目根目录
'build_dir' => base_path(),

// 指定目录
'build_dir' => '/path/to/project',

// 相对路径
'build_dir' => './',
```

### 入口文件

```php
// 指定入口文件
'main_file' => 'bin/app',

// 相对路径
'main_file' => './app.php',

// 绝对路径
'main_file' => '/path/to/app.php',
```

### 排除模式

```php
// 排除测试目录
'exclude_pattern' => '/^((?!tests\/).)*$/',

// 排除多个目录
'exclude_pattern' => '/^((?!tests\/|test\/|\.git\/).)*$/',

// 包含特定目录
'exclude_pattern' => '/^((?!vendor\/larmias\/).)*$/',
```

### 排除文件

```php
// 排除单个文件
'exclude_files' => [
    'phpunit.xml',
],

// 排除多个文件
'exclude_files' => [
    'phpunit.xml',
    'phpunit.xml.dist',
    'composer.json',
    'composer.lock',
    'README.md',
],

// 排除目录
'exclude_files' => [
    'tests',
    'test',
    '.git',
],
```

## 高级用法

### 自定义 PHAR 存根

```php
namespace App\Phar;

use Larmias\Phar\Builder;

class CustomBuilder extends Builder
{
    protected function getPharStub(): string
    {
        return sprintf("#!/usr/bin/env php
<?php
define('LARMIAS_IN_PHAR', true);
Phar::mapPhar('%s');
require 'phar://%s/%s';
__HALT_COMPILER();
", $this->config['phar_alias'], $this->config['phar_alias'], $this->config['main_file']);
    }
}
```

### 使用模板变量

```php
// 配置中使用模板变量
$builder = new Builder([
    'phar_file' => 'build/app-{version}-{date}.phar',
    'version' => '1.0.0',
    'date' => date('Y-m-d'),
]);

$builder->build();
```

### 环境检查

```php
use Larmias\Phar\Builder;

$builder = new Builder();

// 检查环境
$builder->checkEnv();
```

## 实际应用

### 打包命令行应用

```php
// bin/app
#!/usr/bin/env php
<?php

require __DIR__ . '/../vendor/autoload.php';

$app = new Application();
$app->run();
```

```php
// config/phar.php
return [
    'phar_file' => 'build/app.phar',
    'phar_alias' => 'app.phar',
    'build_dir' => base_path(),
    'main_file' => 'bin/app',
    'exclude_files' => [
        'tests',
        'test',
        '.git',
        '.env',
        'composer.json',
        'composer.lock',
    ],
];
```

### 打包 Web 应用

```php
// public/index.php
<?php

require __DIR__ . '/../vendor/autoload.php';

$app = new Application();
$app->run();
```

```php
// config/phar.php
return [
    'phar_file' => 'build/webapp.phar',
    'phar_alias' => 'webapp.phar',
    'build_dir' => base_path(),
    'main_file' => 'public/index.php',
    'exclude_files' => [
        'tests',
        'test',
        '.git',
        '.env',
        'composer.json',
        'composer.lock',
    ],
];
```

### 打包微服务

```php
// bin/server
#!/usr/bin/env php
<?php

require __DIR__ . '/../vendor/autoload.php';

$server = new Server();
$server->start();
```

```php
// config/phar.php
return [
    'phar_file' => 'build/service.phar',
    'phar_alias' => 'service.phar',
    'build_dir' => base_path(),
    'main_file' => 'bin/server',
    'exclude_files' => [
        'tests',
        'test',
        '.git',
        '.env',
        'composer.json',
        'composer.lock',
    ],
];
```

## PHAR 配置

### PHP 配置

```ini
; php.ini
phar.readonly = Off
```

### 运行 PHAR 文件

```bash
# 直接运行
php build/app.phar

# 添加执行权限后运行
chmod +x build/app.phar
./build/app.phar

# 使用 PHP 运行
php -d phar.readonly=0 build/app.phar
```