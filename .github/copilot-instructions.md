# Larmias 核心规则

本仓库为 `larmias/larmias`，PHP `>=8.1` 常驻内存框架。以下规则适用于所有 PHP 代码。

## 编码规约（必须）

- 必须每个 PHP 文件以 `<?php` 开头，空一行后写 `declare(strict_types=1);`。
- 必须使用 PSR-4 自动加载，命名空间与目录一一对应。
- 必须遵守 `.php-cs-fixer.php` 规则集：`@PSR2`、`@Symfony`、`@DoctrineAnnotation`、`@PhpCsFixer`。
- 必须使用短数组 `[]` 与短 `list()` 语法。
- 必须使用单引号字符串，字符串连接使用一个空格。
- 必须导入全局类、函数、常量，函数用 `use function`、常量用 `use const`。
- 必须保持 `ordered_imports`：class → function → const，组内字母升序。
- 必须保持类元素顺序：常量 → 属性 → 构造函数 → 公开方法 → 受保护方法 → 私有方法。
- 必须为新增或修改的方法声明参数类型与返回类型，无返回值写 `: void`。
- 必须通过构造函数注入或 `$container->get()` 获取依赖。
- 服务提供者必须让 `register()` 只做 `bindIf()` 绑定与 `addHandler()` 注册，`boot()` 才做发布、扫描、监听。
- 必须把可发布配置放在 `src/<module>/publish/<name>.php`，并在 `boot()` 中调用 `publishes()`。
- 必须把注解类放 `Annotation/`、处理器放 `Annotation/Handler/`，处理器实现 `AnnotationHandlerInterface`。
- 必须通过 `Larmias\Contracts` 接口与 `ContainerInterface` 获取其他组件的服务；`Larmias\Support`、`Larmias\Collection`、`Larmias\Codec`、`Larmias\Stringable` 可直接使用。
- 必须通过 `Larmias\Engine` 抽象使用 Swoole / Workerman；引擎驱动只允许出现在 `src/engine-swoole`、`src/engine-workerman`。
- 必须为每个组件保留 `composer.json`，并在根 `composer.json` 的 `replace` 中登记包名。
- 必须把全局函数写入 `src/<module>/src/functions.php`，并在根 `composer.json` 的 `autoload.files` 注册。
- 必须把测试放在 `tests/<Component>/<Subject>Test.php`，命名空间为 `LarmiasTest\<Component>`。
- 必须使用 PHP 8.1+ 原生语法：构造器属性提升、`readonly` 属性、枚举。

## 禁止事项

- 禁止 Yoda 写法（`yoda_style` 的 `equal`、`identical` 均为 false）。
- 禁止编写 `@author` 注释。
- 禁止使用 `array()`、长 `list()` 语法与无插值双引号字符串。
- 禁止删除或绕过 `declare(strict_types=1);`。
- 禁止在 `src/contracts/src/` 放入实现类、具体依赖或第三方框架类型（PSR 接口除外）。
- 禁止组件直接依赖 `Larmias\Framework\Application` 具体实现，只能依赖 `ApplicationInterface`。
- 禁止在 `src/engine-swoole`、`src/engine-workerman` 之外的目录调用 `Swoole\*`、`Workerman\*` API。
- 禁止在 `register()` 中启动服务、扫描类或发布配置。
- 禁止修改 `src/contracts/src/` 接口签名而不修改全部实现类。
- 禁止新增第三方依赖而不写入对应 `composer.json` 的 `require` / `require-dev`。
- 禁止修改 `vendor/`、`docs/node_modules/`、`build/vendor/`、`docs/.vitepress/dist`、`docs/.vitepress/cache`。
- 禁止提交 `composer.lock`、`.env`、`runtime/`、`.idea/`、`*.log`。
- 禁止让 `tests/` 成为生产代码的运行期依赖。
- 禁止在 `src/` 中使用 `var_dump()`、`print_r()`、`die()`、`exit()`（`src/var-dump` 与命令入口除外）。
- 禁止新增 `phpstan` baseline 或 `ignoreErrors` 绕过静态分析。

## 验证命令

```bash
composer analyse                        # phpstan level 5
composer cs-fix src                     # php-cs-fixer
php tests/phpunit --engine=none         # PHPUnit
cd docs && npm ci && npm run build      # VitePress（Node 20）
```
