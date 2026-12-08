# 国际化组件

`larmias/translation` 提供多语言翻译，支持 PHP / JSON / YAML 语言文件、变量替换、回退语言，以及按请求自动探测语言的中间件。

## 安装与服务注册

```bash
composer require larmias/translation
```

`TranslationServiceProvider` 通过 `extra.larmias.providers` 自动注册，并用 `bindIf` 把 `TranslatorInterface` 绑定到 `Translator`（可在之前自行绑定实现来覆盖）：

```php
use Larmias\Contracts\TranslatorInterface;

/** @var TranslatorInterface $translator */
$translator = $container->get(TranslatorInterface::class);
```

## 配置

发布配置到 `config/translation.php`：

```php
return [
    'locale' => 'zh_CN',          // 默认语言
    'fallback_locale' => 'zh_CN', // 回退语言
    'path' => null,               // 语言文件目录；null 表示不自动加载
];
```

## 语言文件

### 目录结构

`path` 目录下支持两种布局，可混用：

```
resources/lang/
├── en_US.php          # ① 平铺语言文件：文件名 = 语言名，直接作为该语言的键值对
├── zh_CN.php
└── en_US/             # ② 语言子目录：其中的文件按文件名作为分组
    ├── errors.php     #   → errors 分组
    └── validation.php #   → validation 分组
```

规则：

- `path/{locale}.{php|yml|yaml|json}`：文件名与语言名相同，内容合并到该语言的**根级**；
- `path/{locale}/` 目录内的文件：文件名作为**分组名**，内容合并到该语言的对应分组下（同名文件仍与语言名相同则并入根级）。

::: warning 平铺分组文件不会被加载
把 `errors.php` 直接放在 `path/` 根目录（与 `en_US.php` 平级）**不会**被自动加载，`trans('errors.not_found')` 会原样返回 key。分组文件必须放进 `path/{locale}/` 子目录，或通过 `load()` 手动加载。
:::

### 文件格式

按扩展名解析：

| 扩展名 | 解析方式 |
| --- | --- |
| `php` | `require` 并返回数组 |
| `json` | `json_decode(..., true)`，解析失败视为空数组 |
| `yml` / `yaml` | `yaml_parse_file()`，**需安装 PHP yaml 扩展**；未安装时忽略该文件，不报错 |

## 基本使用

```php
$translator->trans('hello');                        // 当前语言
$translator->trans('greeting', ['name' => 'John']); // 带变量
$translator->trans('hello', [], 'en_US');           // 指定语言
$translator->trans('errors.not_found');             // 分组 key（点号访问）
```

`trans(string $key, array $vars = [], ?string $locale = null): string` 的行为：

- 语言优先级：显式 `$locale` > 上下文语言 > 配置默认 `locale`；
- 按点号取 key（支持分组），**取不到时返回 key 本身**，不抛异常；
- 当前语言无此 key 而回退语言有时，自动改用回退语言翻译；
- 命中文案后做变量替换。

### 变量替换

占位符用花括号 `{name}`，不是冒号 `:name`：

```php
// en_US.php
return [
    'welcome' => 'Welcome, {name}! Today is {date}.',
];

$translator->trans('welcome', ['name' => 'John', 'date' => '2024-01-01']);
// 'Welcome, John! Today is 2024-01-01.'
```

占位符名仅限 `\w+`，缺失的变量替换为空串（如 `X{foo}Y` → `XY`）。

## 语言切换

```php
$translator->setLocale('en_US');   // 写入上下文
$translator->getLocale();          // 当前语言
$translator->setFallbackLocale('zh_CN');
$translator->getFallbackLocale();
```

语言存入上下文（键为 `TranslatorInterface::class . '::locale'`），因此同一请求 / 协程内的切换互不影响；`getLocale()` 取不到时返回配置默认 `locale`。`setLocale()` / `setFallbackLocale()` 返回 `self`，可链式调用。

## 检查与手动加载

```php
$translator->has('hello');              // 当前语言是否有该 key
$translator->has('hello', 'en_US');     // 指定语言

$translator->load('/path/to/en_US.php', 'en_US');
$translator->load('/path/to/errors.php', 'en_US', 'errors');         // 指定分组名
$translator->load(['/path/to/a.php', '/path/to/b.php'], 'en_US', 'common');
```

`load(string|array $file, string $locale, ?string $groupName = null): array` 把文件解析后合并进指定语言（可指定分组），返回该语言当前已加载的全部数据；不存在的文件被跳过。

## 请求语言探测中间件

`Larmias\Translation\Middleware\TranslateMiddleware` 从请求中探测语言，非空时调用 `setLocale()`：

```php
use Larmias\Translation\Middleware\TranslateMiddleware;

// 作为路由 / 全局中间件注册（见「路由」「中间件」文档）
```

探测顺序（取第一个非空值）：

1. 查询参数 `lang`（键名来自 `translation.request_var`，默认 `lang`）；
2. 请求体参数 `lang`；
3. 请求头 `larmias_lang`（`translation.header_var`，默认 `larmias_lang`）；
4. Cookie `larmias-lang`（`translation.cookie_var`，默认 `larmias-lang`）；
5. `Accept-Language` 头：取开头连续的字母 / 数字 / 连字符并转为小写，如 `en-US,en;q=0.9` → `en-us`。

均未命中时不修改当前语言，沿用配置默认。三个键名可在 `config/translation.php` 中用 `header_var` / `cookie_var` / `request_var` 覆盖。

## 回退语言

当前语言找不到 key 时，若 `fallback_locale` 有该 key 则自动使用回退语言文案（沿用同一组变量）。找到即停，不做多级语言链——`fallback_locale` 只有一个。

## 与验证组件配合

`ValidatorServiceProvider` 在容器已绑定 `TranslatorInterface` 时给验证器注入翻译器；验证消息会先用 `has()` 检查、再用 `trans()` 翻译。把验证错误文案放进 `validation.php` 之类的分组文件（如 `path/zh_CN/validation.php`），用 `trans('validation.required')` 即可。
