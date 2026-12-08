# 常量

常量组件提供「常量 + 描述字典」的能力：通过注解为常量附加文本、键名等元信息，再用 `getXxx()` 形式的方法读取，避免到处写 `switch` 映射。支持普通类常量与 PHP 枚举两种用法。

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

### 注解说明

| 注解 | 目标 | 参数 | 说明 |
| --- | --- | --- | --- |
| `#[Text]` | 类常量 | `string $text` | 设置常量的 `text` 字段，等价于 `#[Dict(['text' => ...])]` |
| `#[Dict]` | 类常量 | `array $value` | 合并多个字典字段，如 `['key' => '...', 'count' => 3]` |

两个注解都只作用于**类常量**（`Attribute::TARGET_CLASS_CONSTANT`）。

### getXxx() 方法

`AbstractConstants` 通过 `__callStatic()` 实现动态方法：

- 方法名必须以 `get` 开头，后接字段名（不区分大小写），如 `getText()` → `text`、`getSortOrder()` → `sortorder`；
- 第一个参数是常量值，必填；
- 返回 `all()[常量值][字段名]`，找不到返回 `null`；
- 若结果是字符串，会走翻译（见下）。

```php
UserStatus::getText(999);            // null
UserStatus::getText(999, [], 'fallback'); // null（第三个参数是翻译 locale，不是默认值）
```

::: warning 常见误区
`getXxx($value, $vars, $locale)` 的第二个参数是翻译变量、第三个是语言，都不是「找不到时的默认值」。另外方法名必须以 `get` 开头，否则抛 `ConstantsException('The function is not defined.')`；不传常量值会抛 `ConstantsException('The Arguments is required.')`。
:::

### all()

`all(): array` 通过反射读取当前类的所有常量及其注解，构建「常量值 => 字段字典」的映射，结果按类缓存：

- 不同类之间互不干扰（测试专门验证了 `FirstConstants::all()` 不含 `SecondConstants` 的内容）；
- 枚举常量：`BackedEnum` 取 `value`，纯枚举取 `name`；
- 同一个常量上的多个 `#[Dict]` 会合并，`#[Text]` 写入 `text` 键。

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
```

`EnumConstantsTrait`：

- 静态调用把 `BackedEnum` 转为 `value`、纯 `UnitEnum` 转为 `name` 再查字典；
- 实例方法 `__call()` 同样支持 `$enum->getText()`；
- 若 trait 用在非枚举类上，抛 `ConstantsException('This trait must in enum')`。

## 翻译

当字典值是字符串、且应用上下文中存在 `TranslatorInterface` 时，`getValue()` 会调用 `translator->trans($key, $vars, $locale)` 进行翻译：

```php
UserStatus::getText(UserStatus::ENABLED, ['name' => 'Tom'], 'en');
```

若容器未初始化或没有绑定 `TranslatorInterface`，则直接返回原字符串。因此字典里既可以放最终文案，也可以放翻译键。

## 异常

`Larmias\Constants\Exceptions\ConstantsException`（继承 `RuntimeException`）用于：

- 方法名不以 `get` 开头：`The function is not defined.`；
- 未传常量值：`The Arguments is required.`；
- `EnumConstantsTrait` 用在非枚举类：`This trait must in enum`。
