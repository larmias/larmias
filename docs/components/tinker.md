# Tinker

Tinker 提供基于 PsySH 的命令行交互式 REPL，可在运行中的应用上下文里访问容器、调用服务与执行代码。

## 安装

```bash
composer require larmias/tinker
```

`larmias/tinker` 的 `composer.json` 未声明 PsySH 依赖，应用需自行安装 `psy/psysh`（仓库根要求 `^0.10 || ^0.11 || ^0.12`）。

服务提供者自动注册 `tinker` 命令。发布配置：

```bash
php bin/larmias vendor:publish
```

## 使用

```bash
# 进入交互 REPL
php bin/larmias tinker

# 启动前引入文件（可多个，空格分隔）
php bin/larmias tinker include path/to/a.php path/to/b.php

# 执行一段代码后退出
php bin/larmias tinker --execute="dump(app()->getContainer());"
```

| 项 | 名称 | 说明 |
| --- | --- | --- |
| 参数 | `include` | 数组，启动 REPL 前引入的文件 |
| 选项 | `execute` | 可选值，提供代码时直接执行并退出 |

::: warning
`execute` 是可选值选项：只写 `--execute` 而不给代码时，仍进入交互 REPL。`--execute` 执行出错时由 Tinker 打印异常。
:::

命令在引擎运行容器中执行，可直接访问常驻服务。命令只接受上表的参数与选项；本组件仅把 `usePcntl` 传给 PsySH，其他 PsySH 选项需按其自身方式配置。

## 配置

`config/tinker.php`：

```php
return [
    'usePcntl' => false,
    'command_white_list' => ['list'],
    'commands' => [],
    'alias' => [],
    'dont_alias' => [],
    'casters' => [],
];
```

| 配置 | 默认值 | 说明 |
| --- | --- | --- |
| `usePcntl` | `false` | 传给 PsySH，是否使用 pcntl |
| `command_white_list` | `['list']` | 应用已注册命令中，可在 Tinker 内调用的命令名 |
| `commands` | `[]` | 额外命令类，由容器获取后加入 Shell |
| `alias` | `[]` | 强制参与类别名的前缀，即使类位于 vendor 目录 |
| `dont_alias` | `[]` | 不参与类别名的前缀 |
| `casters` | `[]` | 自定义展示器 `类名 => 回调`，同名键覆盖内置展示器 |

::: tip 短类名
类别名启用后可用短类名（如 `User`）访问类，首次使用时输出 `[!] Aliasing 'User' to 'App\Models\User' for this Tinker session.`。默认只处理带命名空间且不在 vendor 目录下的类；`alias` 强制包含且优先级高于 `dont_alias`，`dont_alias` 强制排除。同名短类取 classmap 中的第一个。
:::

::: warning
类别名读取 `vendor/composer/autoload_classmap.php`。`COMPOSER_VENDOR_DIR` 环境变量可指定 vendor 路径，缺省为应用根目录下的 `vendor`；classmap 文件不存在时命令报错。
:::

## 内置展示器

| 目标类 | 方法 | 效果 |
| --- | --- | --- |
| `Larmias\Collection\Collection` | `castCollection` | 以 `all` 虚拟属性展示集合内容 |
| `Stringable` | `castStringable` | 以 `value` 虚拟属性展示字符串值 |
| `Symfony\Component\Console\Application` | `castApplication` | 虚拟属性取同名方法返回值；当前 Symfony Application 无这些方法，通常不显示额外属性 |

可通过 `casters` 追加自定义展示器。

## 与 Web Tinker 的关系

[Web Tinker](./web-tinker.md) 提供浏览器版本，复用本组件的类别名加载与展示器，并读取 `config/tinker.php` 中的 `alias` / `dont_alias` 配置。
