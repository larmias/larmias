# Tinker

Tinker 是基于 PsySH 的交互式 REPL，可在命令行与当前应用交互：访问容器、执行代码、调用服务，无需重启常驻服务。

## 安装

```bash
composer require larmias/tinker
```

组件通过 `TinkerServiceProvider` 在 `boot()` 中注册 `tinker` 命令并发布配置：

```bash
php bin/larmias vendor:publish
```

## 使用

```bash
# 进入交互 REPL
php bin/larmias tinker

# 启动前引入文件（可多个）
php bin/larmias tinker include path/to/file.php

# 直接执行一段代码（非交互）
php bin/larmias tinker --execute="dump(app()->getContainer());"
```

命令定义（`TinkerCommand`）：

| 项 | 名称 | 说明 |
| --- | --- | --- |
| 参数 | `include` | 数组，启动 REPL 前引入的文件 |
| 选项 | `execute` | 可选值，直接执行给定代码后退出 |

## 配置

`config/tinker.php`：

```php
<?php

return [
    // PsySH 配置，见 https://github.com/bobthecow/psysh/wiki/Config-options
    'usePcntl' => false,

    // 在 Tinker 中可用的应用命令白名单
    'command_white_list' => ['list'],

    // 额外注册到 Tinker 的命令类
    'commands' => [],

    // 类别名：允许用短类名访问，如 User 代替 App\Model\User
    'alias' => [],

    // 不参与类别名的类/命名空间前缀
    'dont_alias' => [],

    // 自定义展示器：类名 => Caster 回调
    'casters' => [],
];
```

配置项说明：

- `usePcntl`：传给 PsySH `Configuration::setUsePcntl()`，默认 `false`；
- `command_white_list`：从应用已注册命令中挑选可在 Tinker 内执行的命令名；
- `commands`：额外的命令类，通过容器获取后加入 Shell；
- `alias` / `dont_alias`：交给 `ClassAliasAutoloader`，控制短类名的别名注册；
- `casters`：追加到 PsySH Presenter 的展示器。

::: tip 类别名机制
`ClassAliasAutoloader` 读取 `vendor/composer/autoload_classmap.php`，把类的短名（如 `User`）映射为全限定类名，注册为自动加载器，在 REPL 中直接用短名访问。默认排除 vendor 目录下的类；`alias` 中的前缀会强制包含，`dont_alias` 中的前缀会强制排除。
:::

## 内置展示器

`TinkerCaster` 提供三个展示器，默认已注册：

| 目标类 | 方法 | 效果 |
| --- | --- | --- |
| `Larmias\Collection\Collection` | `castCollection()` | 以 `all` 虚拟属性展示集合内容 |
| `Stringable` | `castStringable()` | 以 `value` 虚拟属性展示字符串值 |
| `Symfony\Component\Console\Application` | `castApplication()` | 展示应用路径、环境等虚拟属性 |

可通过 `casters` 配置追加自定义展示器。

## 与 Web Tinker 的关系

本组件提供命令行 REPL；[Web Tinker](./web-tinker.md) 提供浏览器版本，并复用了本组件的 `ClassAliasAutoloader` 与 `TinkerCaster`。
