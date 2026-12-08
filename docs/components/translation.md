# 国际化组件

`larmias/translation` 提供多语言翻译，支持 PHP / JSON / YAML 语言文件、变量替换、回退语言，以及按请求自动探测语言的中间件。

## 安装与配置

```bash
composer require larmias/translation
```

发布配置为 `config/translation.php`：

```php
return [
    'locale' => 'zh_CN',          // 默认语言
    'fallback_locale' => 'zh_CN', // 回退语言
    'path' => null,               // 语言文件目录，null 表示不自动加载
];
```

## 语言文件

### 目录结构

与常见「按语言建子目录」不同，`path` 目录下直接放以语言命名的文件：

```
resources/lang/
├── en_US.php        # en_US 语言的键值对
├── zh_CN.php
├── validation.php   # 额外分组（见下）
└── errors.php
```

`Translator::loadLocale()` 首次用到某语言时，会：

1. 加载 `path/{locale}` 这个文件（如果存在）；
2. 把 `path/` 下所有文件都加载一遍——文件名不等于语言名的，作为**分组名**加载（例如 `errors.php` 加载为 `errors` 组）。

两种定位方式：

```php
// 语言文件 en_US.php 中直接是键值对
return [
    'hello' => 'Hello',
    'greeting' => 'Hello, {name}!',
];

// 分组文件 errors.php
return [
    'not_found' => 'Not Found',
    'server_error' => 'Server Error',
];
```

对应 key：`hello`、`greeting`、`errors.not_found`。

### 文件格式

`parse()` 按扩展名处理三种格式：

- **PHP**（`php`）：`require` 文件并返回数组；
- **JSON**（`json`）：`json_decode(..., true)`；
- **YAML**（`yml` / `yaml`）：调用 `yaml_parse_file()`，需要安装 YAML 扩展，否则视为空数组。

::: warning
YAML 支持依赖 PHP 的 `yaml` 扩展（`yaml_parse_file`）。未安装时 YAML 文件会被忽略，不会报错。文档旧版把 YAML 当成开箱即用，需注意这一点。
:::

## 基本使用

```php
use Larmias\Contracts\TranslatorInterface;

/** @var TranslatorInterface $translator */
$translator = $container->get(TranslatorInterface::class);

$translator->trans('hello');                       // 当前语言
$translator->trans('greeting', ['name' => 'John']); // 带变量
$translator->trans('hello', [], 'en_US');           // 指定语言
$translator->trans('errors.not_found');             // 分组 key
```

`trans(string $key, array $vars = [], ?string $locale = null): string` 的流程：

1. 确定语言（显式参数 > 当前上下文语言 > 配置默认）；
2. 加载该语言的语言包；
3. 当前语言无此 key 但回退语言有时，递归用回退语言翻译；
4. 用 `Arr::get()` 按点号取 key，取不到时**返回 key 本身**；
5. 用 `Str::template()` 替换变量。

### 变量替换语法

变量用**花括号** `{name}`，不是冒号 `:name`：

```php
// en_US.php
return [
    'welcome' => 'Welcome, {name}! Today is {date}.',
];

$translator->trans('welcome', ['name' => 'John', 'date' => '2024-01-01']);
// 'Welcome, John! Today is 2024-01-01.'
```

这与 `Larmias\Stringable\Str::template()` 的默认分隔符一致；占位符名仅限 `\w+`，缺失变量替换为空串。

## 语言切换

```php
$translator->setLocale('en_US');   // 写入上下文（ContextInterface）
$translator->getLocale();          // 当前语言
$translator->setFallbackLocale('zh_CN');
$translator->getFallbackLocale();
```

`setLocale()` 把语言存入上下文（键 `TranslatorInterface::class::locale`），因此同一请求/协程内的切换互不影响；`getLocale()` 取不到时返回配置的 `locale`。`setLocale()` / `setFallbackLocale()` 返回 `self`，可链式调用。

## 检查与手动加载

```php
$translator->has('hello');              // 当前语言是否有该 key
$translator->has('hello', 'en_US');     // 指定语言

// 手动加载语言文件
$translator->load('/path/to/en_US.php', 'en_US');
$translator->load('/path/to/errors.php', 'en_US', 'errors');  // 指定分组名
$translator->load(['/path/to/a.php', '/path/to/b.php'], 'en_US', 'common');
```

`load(string|array $file, string $locale, ?string $groupName = null): array` 返回该语言当前已加载的全部数据。传 `$groupName` 时合并到该分组下。

## 中间件

`Larmias\Translation\Middleware\TranslateMiddleware` 从请求中探测语言并调用 `setLocale()`：

```php
use Larmias\Translation\Middleware\TranslateMiddleware;

// 作为路由/全局中间件注册（见「路由」「中间件」文档）
```

探测顺序（取第一个非空值）：

1. 查询参数 `lang`（键名来自 `translation.request_var`，默认 `lang`）；
2. 请求体参数 `lang`；
3. 请求头 `larmias_lang`（`translation.header_var`，默认 `larmias_lang`）；
4. Cookie `larmias-lang`（`translation.cookie_var`，默认 `larmias-lang`）；
5. `Accept-Language` 头部（取第一段并转小写）。

三个键名均可在 `config/translation.php` 中用 `header_var` / `cookie_var` / `request_var` 覆盖。

## 回退语言

`trans()` 在当前语言找不到 key 时，若回退语言有该 key 则自动递归使用回退语言（保持同一组变量）。找到即停，不做多级语言链——`fallback_locale` 只有一个。

## 与验证组件配合

`ValidatorServiceProvider` 在容器有 `TranslatorInterface` 时给验证器注入翻译器，验证消息会经翻译处理。把验证错误文案放进 `validation.php` 之类的分组文件，用 `trans('validation.required')` 即可。
