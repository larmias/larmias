# 打包组件

打包组件（`larmias/phar`）把应用目录打包为单个 PHAR 文件，支持排除规则、模板变量与自定义 stub。

## 安装与配置

```bash
composer require larmias/phar
```

`PharServiceProvider` 注册 `phar:build` 命令。发布配置 `config/phar.php`（模板默认）：

```bash
php bin/larmias vendor:publish -p Larmias\Phar\Providers\PharServiceProvider
```

```php
return [
    'build_dir' => '',
    'phar_file' => '{build_dir}/larmias.phar',
    'phar_alias' => 'larmias',
    'main_file' => 'bin/larmias.php',
    'exclude_pattern' => '#^(?!.*(composer.json|/.github/|/.idea/|/.git/|/.setting/|/runtime/|/vendor-bin/|/build/))(.*)$#',
    'exclude_files' => [
        '.env', 'LICENSE', 'composer.json', 'composer.lock', 'larmias.phar',
    ],
];
```

| 配置 | 说明 |
| --- | --- |
| `build_dir` | 要打包的项目根目录。**必须设置**，否则抛 `RuntimeException('config not set build dir.')` |
| `phar_file` | 输出 PHAR 路径，支持 `{键名}` 模板变量 |
| `phar_alias` | PHAR 别名，用于 `Phar::mapPhar()` |
| `main_file` | 入口脚本（相对 PHAR 根目录） |
| `exclude_pattern` | 传给 `Phar::buildFromDirectory()` 的**正则**：模板默认是「排除常见开发目录」的负向前瞻 |
| `exclude_files` | 打包后从 PHAR 中逐个删除的相对路径列表 |

## 打包

### 命令行

```bash
php bin/larmias phar:build
```

命令读取 `config('phar', [])` 构造 `Builder` 并调用 `build()`，成功时输出提示信息。

### 代码调用

```php
use Larmias\Phar\Builder;

$builder = new Builder([
    'build_dir' => base_path(),
    'phar_file' => 'build/app.phar',
]);
$builder->build();
```

`Builder::__construct(array $config = [])` 会把传入配置与发布模板合并，因此只需覆盖要改的键。

### 环境与运行

构建需要开启 `phar` 扩展并关闭 `phar.readonly`：

```bash
php -d phar.readonly=0 bin/larmias phar:build
```

```ini
; php.ini
phar.readonly = Off
```

::: warning 检查顺序
`build()` **先**检查环境（扩展与 `phar.readonly`）再校验 `build_dir`。若 `phar.readonly=On`，即使没设置 `build_dir`，也会先抛 `The 'phar.readonly' is 'On'...`，而不是 `config not set build dir.`。
:::

运行打包好的 PHAR：

```bash
php build/app.phar
chmod +x build/app.phar && ./build/app.phar
```

## 模板变量

`phar_file` 中的 `{键名}` 按配置数组替换：

```php
$builder = new Builder([
    'build_dir' => base_path(),
    'phar_file' => 'build/app-{version}-{date}.phar',
    'version' => '1.0.0',
    'date' => date('Y-m-d'),
]);
// → build/app-1.0.0-2026-12-08.phar
```

::: warning
模板变量缺失时会被替换为**空字符串**。默认配置里没有 `version` / `date` 键，若写了 `{date}` 却没在配置中提供该键，会得到 `app-.phar` 这样的文件名。
:::

## 自定义 Stub

继承 `Builder`，覆写受保护的 `getPharStub()`：

```php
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

默认 stub 定义 `LARMIAS_IN_PHAR` 常量、以 `phar_alias` 调用 `Phar::mapPhar()`，再 `require 'phar://alias/main_file'`。

## 环境检查

```php
$builder = new Builder();
$builder->checkEnv();   // 只检查扩展与 phar.readonly，不检查 build_dir
```

`checkEnv()` 在以下情况抛 `RuntimeException`：

- `phar` 扩展未加载：`The 'phar' extension is required for build phar package`；
- `phar.readonly` 为 On：`The 'phar.readonly' is 'On', build phar must setting it 'Off'`。

`build()` 内部会先调用 `checkEnv()`，正常打包无需单独调用。
