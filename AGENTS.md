# AGENTS.md

本文件是本仓库对所有编码 Agent 的唯一事实来源。规则适用于根目录及全部子目录。

## 1. 项目概述

- 包名：`larmias/larmias`，类型 `library`，许可证 MIT，主页 https://larmias.github.io/larmias/
- 定位：常驻内存（memory resident）PHP 开发框架，事件循环 + 多进程，支持 HTTP / WebSocket / TCP / UDP Server
- PHP 要求：`>=8.1`（`composer.json` → `require.php`）
- 必需扩展：`ext-mbstring`、`ext-ctype`、`ext-json`、`ext-fileinfo`、`ext-redis`、`ext-curl`、`ext-openssl`、`ext-pdo`、`ext-gd`、`ext-simplexml`、`ext-libxml`
- 可选扩展：`ext-swoole` `^4.8.*`（`suggest`），仅引擎测试需要
- 运行时依赖（确切约束，来自 `composer.json`）：
  - PSR：`psr/container ^2.0`、`psr/log ^3.0`、`psr/event-dispatcher ^1.0`、`psr/http-message ^1.0`、`psr/http-factory ^1.0`、`psr/http-server-handler ^1.0`、`psr/http-server-middleware ^1.0`、`psr/http-client ^1.0`、`psr/simple-cache ^1.0`
  - 引擎与基础设施：`workerman/workerman ^5.1`、`nikic/fast-route ^1.3`、`symfony/console ^5.0 || ^6.0 || ^7.0`、`symfony/finder ^4.3.2||^5.1`、`league/flysystem ^2.0|^3.0`、`guzzlehttp/guzzle ^6.3|^7.0`、`lcobucci/jwt ^5.3`、`opis/closure ^4.5`、`nikic/php-parser ^5.6`、`godruoyi/php-snowflake ^3.0`、`neuron-core/neuron-ai ^4.1`、`psy/psysh ^0.10.0 || ^0.11.0 || ^0.12.0`
- 开发依赖：`phpunit/phpunit ^10.1.3`、`phpstan/phpstan ^1.10`、`friendsofphp/php-cs-fixer ^3.63`、`mockery/mockery ^1.0`、`revolt/event-loop ^1.0`、`symfony/var-dumper ^6.0`、`swoole/ide-helper dev-master`
- 文档站：VitePress `^1.0` + Vue `^3.4`（`docs/package.json`），CI 使用 Node.js 20
- 本机验证版本：PHP 8.2.36、PHPUnit 10.5.67、PHPStan 1.12.34（配置 level 5）、PHP CS Fixer 3.95.33

## 2. 目录结构与模块边界

```text
src/<module>/                  # 62 个组件包，一个目录一个 composer 包
  composer.json                # 包名 larmias/<module>，PSR-4 Larmias\<Ns>\ → src/
  src/                         # 组件源码，命名空间 Larmias\<Ns>\
    Providers/                 # *ServiceProvider（组件唯一注册入口）
    Annotation/                # 注解类
    Annotation/Handler/        # 注解处理器
    functions.php              # 全局函数，由根 composer.json autoload.files 加载
  publish/                     # 可发布到应用 config/ 的配置模板
src/contracts/src/             # 契约层：只有接口与契约异常，无实现
tests/                         # LarmiasTest\ → 按组件分目录
docs/                          # VitePress 文档站（独立 npm 工程）
build/                         # 发布/构建脚本（独立 composer 工程）
```

模块边界（禁止跨层）：

- `src/contracts/src/` 对内部依赖只能引用 `Larmias\Contracts\*`，可引用 PSR 接口，禁止 `use` 任何组件实现命名空间。
- 组件间服务调用必须依赖 `Larmias\Contracts` 中的接口，并通过 `ContainerInterface` 取实例；工具命名空间 `Larmias\Support`、`Larmias\Collection`、`Larmias\Codec`、`Larmias\Stringable` 可直接使用。
- 组件对外提供的绑定、命令、监听、配置发布，必须由该组件的 `Providers/*ServiceProvider` 完成。
- 根 `composer.json` 的 `extra.larmias.providers` 是服务提供者清单，新增组件必须在此登记。
- 每个子包 `composer.json` 的 `extra.larmias.providers` 必须与实现类一致。
- `docs/` 的代码示例必须与仓库真实 API 一致，禁止引用不存在的类名、方法与配置键。

## 3. 编码规约

- 必须每个 PHP 文件以 `<?php` 开头，空一行后写 `declare(strict_types=1);`（仓库 `src/` 下 1017 个 PHP 文件全部遵守）。
- 必须使用 PSR-4 自动加载，命名空间与目录一一对应，禁止一处文件声明多个命名空间。
- 必须遵守 `.php-cs-fixer.php`：`@PSR2`、`@Symfony`、`@DoctrineAnnotation`、`@PhpCsFixer`。
- 必须使用短数组 `[]` 与短列表 `list()` 语法（`array_syntax`、`list_syntax` = short）。
- 必须使用单引号字符串（`single_quote` = true）；字符串连接使用一个空格（`concat_space` = one）。
- 必须导入全局类、函数、常量（`global_namespace_import` 三项均为 true），函数与常量分别用 `use function`、`use const`。
- 必须保持 `ordered_imports`：class → function → const，组内按字母升序。
- 必须保持类元素顺序：常量 → 属性 → 构造函数 → 公开方法 → 受保护方法 → 私有方法。
- 必须为新增或修改的方法声明参数类型与返回类型，无返回值必须写 `: void`。
- 必须通过构造函数注入或 `$container->get()` 获取依赖，禁止在方法体内自行组装服务图。
- 服务提供者必须：`register()` 只做 `bindIf()` 绑定和 `addHandler()` 注册；`boot()` 才做发布、扫描、监听。
- 必须把可发布配置放在 `src/<module>/publish/<name>.php`，并在 `boot()` 中调用 `publishes()`。
- 必须把注解类放 `Annotation/`，处理器放 `Annotation/Handler/`，处理器实现 `AnnotationHandlerInterface`。
- 必须通过 `Larmias\Engine` 抽象使用 Swoole / Workerman；除 `src/engine-swoole`、`src/engine-workerman` 外，禁止直接调用 `Swoole\*` / `Workerman\*` API。
- 禁止 Yoda 写法（`yoda_style` 的 `equal`、`identical` 均为 false）。
- 禁止编写 `@author` 注释（`general_phpdoc_annotation_remove` 会移除）。
- 禁止使用 `array()`、`list()` 长语法与无插值双引号字符串。
- 禁止删除或绕过 `declare(strict_types=1);`。
- 禁止修改 `src/contracts/src/` 的接口签名而不修改全部实现类。

## 4. 构建 / 测试 / 验证命令

```bash
# 安装依赖
composer install

# 静态分析（composer script analyse：phpstan level 6）
composer analyse

# 代码风格修复（composer script cs-fix：php-cs-fixer fix $1）
composer cs-fix src

# 代码风格检查（只读）
php vendor/bin/php-cs-fixer fix --dry-run --diff src

# 单元测试（默认套件 unit / engine / integration，见 phpunit.xml.dist）
php tests/phpunit --engine=swoole

# 指定 PHPUnit 套件
php vendor/bin/phpunit -c phpunit.xml.dist --testsuite unit
php vendor/bin/phpunit -c phpunit.xml.dist --testsuite engine
php vendor/bin/phpunit -c phpunit.xml.dist --testsuite integration

# 引擎内测试（需要对应扩展/依赖）
php tests/phpunit --engine=swoole
php tests/phpunit --engine=workerman

# 列出可用测试引擎
php tests/phpunit --list-engines

# 单个测试文件
php tests/phpunit --engine=none tests/Collection/ArrTest.php

# 文档站（CI 同款流程：docs/ 目录，Node 20）
cd docs && npm ci && npm run build
cd docs && npm run dev
```

- `tests/phpunit` 是 `src/testing/bin/larmias-phpunit` 的入口，支持 `--engine`、`--driver`、`--prepend`、`--list-engines`，其余参数原样传给 PHPUnit。
- `tests/bootstrap.php` 负责创建容器、实例化 `Larmias\Framework\Application`（`rootPath = tests/App`）并执行 `discover()`。
- CI 仅 `docs` 发布：`.github/workflows/deploy-docs.yml`（push `main` 且 `docs/**` 变更时触发）。

## 5. 参考实现

| 用途 | 路径 |
| --- | --- |
| DI 容器（bind/make/invoke、PSR-11） | `src/di/src/Container.php` |
| 服务提供者基类（register/boot/publishes/commands/listener） | `src/framework/src/ServiceProvider.php` |
| 应用引导与容器装配 | `src/framework/src/Application.php` |
| 服务发现（命令、进程、监听器登记） | `src/framework/src/ServiceDiscover.php` |
| HTTP Server 请求处理 | `src/http-server/src/Server.php` |
| 路由实现（FastRoute） | `src/routing/src/Router.php`、`src/http-server/src/Routing/Router.php` |
| 组件包完整范例（包定义 + Provider + publish 配置） | `src/cache/composer.json`、`src/cache/src/Providers/CacheServiceProvider.php`、`src/cache/publish/cache.php` |
| 注解与处理器 | `src/di/src/Annotation/Inject.php`、`src/di/src/Annotation/Handler/InjectAnnotationHandler.php` |
| 全局函数注册 | `src/framework/src/functions.php`、`src/support/src/functions.php` |
| 测试基类与样例 | `tests/TestCase.php`、`tests/Collection/ArrTest.php` |

## 6. 禁止事项

- 禁止修改 `vendor/`、`docs/node_modules/`、`build/vendor/`、`docs/.vitepress/dist`、`docs/.vitepress/cache`。
- 禁止提交 `composer.lock`（`.gitignore` 已忽略）、`.env`、`runtime/`、`.idea/`、`*.log`。
- 禁止在 `src/contracts/src/` 中放入实现类、具体依赖或第三方框架类型（PSR 接口除外）。
- 禁止组件直接依赖 `Larmias\Framework\Application` 的具体实现，只能依赖 `ApplicationInterface`。
- 禁止让 `tests/` 成为生产代码的运行期依赖。
- 禁止在 `src/engine-swoole`、`src/engine-workerman` 之外的目录调用 `Swoole\*`、`Workerman\*` API（`extension_loaded()` 检测除外）。
- 禁止新增第三方依赖而不写入对应 `composer.json` 的 `require` / `require-dev`。
- 禁止在 `register()` 中启动服务、扫描类或发布配置。
- 禁止手写绕过 `phpstan`（level 5）与 `php-cs-fixer` 的代码提交。
- 禁止在文档或提交信息中编造版本号、命令与路径；不确定的信息直接省略。
