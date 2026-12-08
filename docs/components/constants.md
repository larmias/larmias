# 常量

常量组件提供「常量 + 描述字典」能力：通过注解为常量附加文本、键名等元信息，再用 `getXxx()` 形式读取，避免到处写 `switch` 映射。支持类常量与 PHP 枚举两种用法。

## 安装

```bash
composer require larmias/constants
```

组件由 Composer 自动注册服务提供者，无需额外配置。

## 类常量用法

继承 `AbstractConstants`，在类常量上标注 `#[Text]` / `#[Dict]`：

```php
use Larmias\Constants\AbstractConstants;
use Larmias\Constants\Annotation\Dict;
use Larmias\Constants\Annotation\Text;

class UserStatus extends AbstractConstants
{
    #[Text('禁用')]
    public const DISABLED = 0;

    #[Text('启用')]
    #[Dict(['key' => 'enabled', 'sort' => 1])]
    public const ENABLED = 1;
}

UserStatus::getText(UserStatus::ENABLED); // "启用"
UserStatus::getKey(UserStatus::ENABLED);  // "enabled"
UserStatus::getSort(UserStatus::ENABLED); // 1
UserStatus::getText(UserStatus::DISABLED);// "禁用"
UserStatus::all();                        // [0 => ['text' => '禁用'], 1 => ['text' => '启用', 'key' => 'enabled', 'sort' => 1]]
```

| 注解 | 目标 | 参数 | 说明 |
| --- | --- | --- | --- |
| `#[Text]` | 类常量 | `string $text` | 设置 `text` 字段，等价于 `#[Dict(['text' => ...])]` |
| `#[Dict]` | 类常量 | `array $value` | 合并多个字典字段，如 `['key' => '...', 'sort' => 3]` |

两个注解都只作用于**类常量**（`Attribute::TARGET_CLASS_CONSTANT`）。

## getXxx() 方法

`AbstractConstants` 支持任意 `get{字段名}()` 形式的静态方法：

- 方法名以 `get` 开头，后接字段名；字段名会被转成**小写**，如 `getSortOrder()` 查 `sortorder` 键；
- 第一个参数是常量值，必填；第二、三个参数分别是翻译变量与语言（见「翻译」）；
- 返回 `all()[常量值][字段名]`，找不到返回 `null`；
- 结果是字符串时会走翻译。

::: warning 字典键必须用小写
字段名在查找时被 `strtolower()` 处理，因此 `#[Dict(['sortOrder' => 2])]` 这样的驼峰键**无法**通过 `getSortOrder()` 读取。字典键请统一用小写（如 `sortorder` 或 `sort`）。
:::

```php
UserStatus::getText(999);                    // null
UserStatus::getText(999, [], 'fallback');    // null（第二、三参数是翻译变量与语言，不是默认值）
UserStatus::missing(1);                      // 抛 ConstantsException: The function is not defined.
UserStatus::getText();                       // 抛 ConstantsException: The Arguments is required.
```

## all()

`all(): array` 返回「常量值 => 字段字典」的映射，结果按类缓存、不同类互不干扰。

- `BackedEnum` 取 `value`，纯枚举取 `name` 作为键；
- 同一常量上的多个 `#[Dict]` 会合并，`#[Text]` 写入 `text` 键；
- 无注解的常量不会出现在结果中。

## 枚举用法

枚举通过 `EnumConstantsTrait` 使用同样的注解能力：

```php
use Larmias\Constants\Annotation\Dict;
use Larmias\Constants\Annotation\Text;
use Larmias\Constants\Traits\EnumConstantsTrait;

enum UserStatusEnum: int
{
    use EnumConstantsTrait;

    #[Text('启用')]
    #[Dict(['key' => 'enabled'])]
    case STATUS_ENABLED = 1;

    #[Text('禁用')]
    case STATUS_DISABLED = 0;
}

UserStatusEnum::getText(UserStatusEnum::STATUS_ENABLED); // "启用"
UserStatusEnum::STATUS_ENABLED->getText();              // "启用"（实例调用）
UserStatusEnum::getText(1);                             // "启用"（静态可直接传 value）
```

静态调用可接受枚举实例、`BackedEnum` 的 `value` 或纯枚举的 `name`；实例调用自动使用当前枚举值。trait 用在非枚举类上时抛 `ConstantsException: This trait must in enum`。

::: warning 枚举的缺失值会抛 TypeError
枚举的 `__call()` / `__callStatic()` 声明返回 `array|string`，因此查询不存在的常量值（如 `UserStatusEnum::getText(999)`）时不会返回 `null`，而是抛 `TypeError`。类常量版本则正常返回 `null`。
:::

## 翻译

当字典值是字符串、且应用上下文中绑定了 `TranslatorInterface` 时，字符串字段会经 `translator->trans($key, $vars, $locale)` 翻译——**所有**字符串字段都会翻译，不限于 `text`：

```php
UserStatus::getText(UserStatus::ENABLED, ['name' => 'Tom'], 'en');
```

未绑定 `TranslatorInterface` 时直接返回原字符串。因此字典里既可以放最终文案，也可以放翻译键。

## 异常与方法速查

`Larmias\Constants\Exceptions\ConstantsException`（继承 `RuntimeException`）用于：方法名不以 `get` 开头（`The function is not defined.`）、未传常量值（`The Arguments is required.`）、trait 用在非枚举类（`This trait must in enum`）。

| 类 / trait | 方法 |
| --- | --- |
| `AbstractConstants` | `all()`、`getXxx()`（静态）、`getValue()` |
| `EnumConstantsTrait` | `all()`、`getXxx()`（静态/实例） |
