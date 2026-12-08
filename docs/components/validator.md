# 验证

`larmias/validation` 用于校验数组数据与 HTTP 请求数据，包含三层能力：

```text
Validator           规则执行器：passes / fails / validated / errors / scene / batch
 ├── RuleSet        一条字段的规则集合，解析 'a|b:1,2' 或数组写法
 │     └── Rule    单个规则（名称 + 参数），负责别名归一化
 ├── Concerns\ValidateRules   55 个内置规则的实现（validateXxx）
 └── ValidateUtils  类型/格式/尺寸判定的原子函数

ValidatorFactory    Validator 的创建入口（可替换实现）
Request\FormRequest 把请求验证封装成类（ValidatesWhenResolved）
Middleware\ValidationMiddleware  执行注解验证与 FormRequest
Provider\ValidatorServiceProvider  绑定契约 + 注入翻译器
```

## 安装与注册

```bash
composer require larmias/validation
```

包通过 `extra.larmias.providers` 自动注册 `ValidatorServiceProvider`，它在 `register()` 里做三件事：

```php
$this->container->bind(ValidatorInterface::class, Validator::class);
$this->container->bind(ValidatorFactoryInterface::class, ValidatorFactory::class);
Validator::maker(function (Validator $validator) {
    if ($this->container->has(TranslatorInterface::class)) {
        $validator->setTranslator($this->container->get(TranslatorInterface::class));
    }
});
```

需要注意 `Validator::maker()` 是**静态**注册：注册后创建的所有 `Validator` 都会执行这些回调；注册之前已经创建的实例不受影响。

## 快速开始

```php
use Larmias\Validation\Validator;

$validator = Validator::make(
    data: ['username' => 'john', 'email' => 'john@example.com', 'age' => 25],
    rules: [
        'username' => 'required|string|min:3|max:20',
        'email' => 'required|email',
        'age' => 'required|integer|min:18',
    ],
);

// 默认验证失败直接抛异常，想自己处理错误时关掉
$validator->failException(false);

if ($validator->passes()) {
    $validated = $validator->validated();
} else {
    $errors = $validator->errors();   // ['字段' => ['消息', ...]]
}
```

| 方法 | 说明 |
|---|---|
| `passes(): bool` | 执行验证，通过返回 `true`；未通过且 `failException = true` 时抛 `ValidatorException` |
| `fails(): bool` | `!passes()`，**同样会抛异常** |
| `validated(): array` | 返回通过校验的数据；若尚未验证会自动执行 `passes()` |
| `errors(): array` | 返回错误数组，只有在 `passes()` / `fails()` / `validated()` 之后才有内容 |
| `failException(bool)` | 是否在失败时抛异常，默认 `true` |
| `batch(bool)` | 是否收集全部错误，默认 `false` |

::: warning `failException` 默认是开着的
很多框架默认"静默返回错误"，这里相反。不加 `failException(false)` 时：

```php
$validator = Validator::make($data, $rules);
$validator->passes();   // 失败直接抛 ValidatorException，$validator->errors() 拿不到
```

异常里也能拿到结构化错误：

```php
use Larmias\Contracts\Validator\ValidatorException;

try {
    $validator->passes();
} catch (ValidatorException $e) {
    $e->getErrors();      // 与 errors() 相同
    $e->getValidator();   // 原验证器实例
    $e->getMessage();     // 所有消息按字段换行拼接
}
```
:::

## 构造方式

```php
// 1. 静态工厂（推荐）
$validator = Validator::make($data, $rules, $messages, $attributes);

// 2. 构造器
$validator = new Validator($data, $rules, $messages, $attributes);

// 3. 工厂契约（容器）
use Larmias\Contracts\Validator\ValidatorFactoryInterface;

$factory = $container->get(ValidatorFactoryInterface::class);
$validator = $factory->make($data, $rules, $messages, $attributes);

// 4. 空验证器 + 链式配置
$validator = Validator::make()
    ->data($data)
    ->rule($rules)
    ->message(['name.required' => '请填写姓名'])
    ->attribute(['name' => '姓名']);
```

`ValidatorFactoryInterface::make()` 的返回类型是 `Larmias\Contracts\ValidatorInterface`，接口只声明了 `validated` / `passes` / `fails` / `errors` 四个方法。想链式调用 `failException()` / `batch()` / `scene()`，要么用 `Validator::make()`，要么断言成 `Larmias\Validation\Validator`。

## 规则写法

### 字符串

```php
$rules = [
    'name' => 'required|string|max:20',
    'age' => 'required|integer|between:18,60',
];
```

解析规则（`RuleSet::parseRule()`）：先按 `|` 切分，再按 `:` 切出名称与参数，参数按 `,` 切分。因此：

- 规则**参数里不能再出现 `|`**（正则除外，见下方注意）；
- `in:1,2` 的参数是 `['1','2']`，都是**字符串**；
- 同一字段重复写同名规则时，**后者覆盖前者**：`'n' => 'min:1|min:10'` 最终只有 `min:10`。

### 数组

```php
$rules = [
    'name' => ['required', 'string', 'max:20'],
    'status' => ['in' => ['enabled', 'disabled']],
    'tags' => ['array'],
    'token' => ['required', 'validToken' => function (string $field, mixed $value): bool {
        return $value === 'secret';
    }],
];
```

数组写法里，纯数字键的值是"规则字符串"（还可以再带 `:` 参数，如 `'length:6'`），字符串键是"规则名 => 参数数组 / 闭包"。

::: warning 关联写法的值必须是数组或闭包
`RuleSet::parseRule()` 对 `'规则名' => 值` 的处理是：值若为**字符串**，会把它当成"又一条规则字符串"去解析，而不是参数。

```php
['in' => ['a', 'b']]              // ✅ 参数数组
['token' => fn ($f, $v) => true]  // ✅ 闭包
['regex' => '/^(a|b)$/']          // ❌ 被当成名为 '/^(a|b)$/' 的规则 → RuleException
['in' => 'a,b']                   // ❌ 被当成名为 'a,b' 的规则 → RuleException
```

要传字符串参数，用数字键的规则字符串（`'regex:/^(a|b)$/'`）或把参数包成数组（`['regex' => ['/^(a|b)$/']]`）。
:::

### Rule 对象

```php
use Larmias\Validation\Rule;

$rules = [
    'age' => [
        Rule::make('required', []),
        Rule::make('integer', []),
        Rule::make('min', [18]),
    ],
];
```

`Rule::make(string $name, array|Closure $args)` 的第二个参数是**必填**的。`Rule` 还负责别名归一化：

| 写法 | 归一化为 |
|---|---|
| `>` | `gt` |
| `>=` | `egt` |
| `<` | `lt` |
| `<=` | `elt` |
| `=` | `eq` |

所以 `'age' => '>:18'` 等价 `gt:18`，但必须带冒号——`'>18'` 会被当成名为 `>18` 的规则而抛 `RuleException`。

::: danger 正则里含 `|` 时不能用字符串写法
`'code' => 'regex:/^(ab|cd)$/'` 会被 `|` 切成两条规则，`preg_match()` 收到残缺的正则并产生 warning，验证必然失败（已实测）：

```php
// 错误：被切成 'regex:/^(ab' 与 'cd)$/'
'code' => 'regex:/^(ab|cd)$/',
// → preg_match(): No ending delimiter '/' found，验证必然失败

// 正确：放进数组元素，整串不再按 | 切分
'code' => ['regex:/^(ab|cd)$/'],

// 更稳妥：参数单独装进数组，避免 ':' 把参数截断
'code' => ['regex' => ['/^(ab|cd)$/']],
'code' => [Rule::make('regex', ['/^(ab|cd)$/'])],
```

注意 `['regex' => '/^(ab|cd)$/']` 这种"关联名 => 字符串"的写法**不生效**（会被当成规则名），必须把参数再包一层数组。
:::

## 内置规则

### 必填与存在性

| 规则 | 通过条件 | 备注 |
|---|---|---|
| `required` | `!is_empty($value)` | `''`、`null`、`[]` 不通过；`0`、`'0'`、`false` 通过 |
| `nullable` | 恒通过 | 同时让该字段在空值时跳过后续普通规则 |
| `present` | `Arr::has($data, $field)` | 字段存在即可，空字符串也算存在 |
| `filled` | 字段不存在 → 通过；存在 → 必须非空 | 只在"存在"时要求非空 |
| `requiredIf:other,value` | `other == value`（**松比较**）时本字段必填 | `1` 与 `'1'` 视为相等 |
| `requiredWith:f1,f2` | 任一字段存在且非空时本字段必填 | |
| `requiredWithout:f1,f2` | 任一字段缺失或为空时本字段必填 | |

### 类型

| 规则 | 通过条件 | 备注 |
|---|---|---|
| `string` | `is_string($value)` | 数字 `123` 不通过 |
| `number` | `ctype_digit((string)$value)` | 只接受**非负整数字符串**，`-1`、`1.5` 不通过 |
| `numeric` | `is_numeric($value)` | 接受负数、小数、数字字符串 |
| `integer` | `FILTER_VALIDATE_INT` | `'18'` 通过，`1.5`、`'1.5'` 不通过 |
| `float` | `FILTER_VALIDATE_FLOAT` | 整数也通过 |
| `boolean` | `in_array($value, [true, false, 0, 1, '0', '1'], true)` | `'yes'`、`'on'` **不通过**，要那种语义用 `accepted` |
| `array` | `is_array($value)` | |
| `alpha` | `ctype_alpha`，空串不通过 | 只含字母 |
| `alphaNum` | `ctype_alnum`，空串不通过 | |
| `alphaDash` | `/^[A-Za-z0-9_-]+$/` | 字母数字下划线中划线 |

### 尺寸与范围

`min` / `max` / `between` / `notBetween` / `length` / `size` 都基于 `ValidateUtils::getSize()` 得到的"尺寸"：

| 数据形态 | 尺寸口径 |
|---|---|
| 数值且该字段规则里含 `number` / `numeric` / `integer` / `float` | 数值本身 |
| 数组 | `count($value)` |
| `SplFileInfo` | `getSize() / 1024`，单位 KB |
| 其它（含字符串） | `mb_strlen((string)$value)` |

也就是说 **`max:20` 一个字符串时是"长度 ≤ 20"，一个 int 时是"数值 ≤ 20"**，取决于字段是否声明了数值类规则。

| 规则 | 说明 |
|---|---|
| `min:v` | 尺寸 ≥ v |
| `max:v` | 尺寸 ≤ v |
| `between:min,max` | 尺寸在闭区间内 |
| `notBetween:min,max` | 尺寸不在区间内 |
| `length:n` | 尺寸等于 n（`size` 是其别名实现） |
| `size:n` | 同 `length` |
| `digits:n` | `ctype_digit` 且长度等于 n |
| `digitsBetween:min,max` | `ctype_digit` 且长度在区间内 |
| `gt` / `egt` / `lt` / `elt` / `eq` | 值比较（`>` / `>=` / `<` / `<=` / `==`），非标量直接判失败 |

::: danger 数字字符串 + 数值类规则会抛 TypeError
`ValidateUtils::getSize()` 声明返回 `int|float`，但在"数值且声明了数值类规则"分支直接 `return $value;`。当 `$value` 是**数字字符串**时（HTTP 表单/JSON 里几乎总是字符串），返回值类型不匹配，在 `declare(strict_types=1)` 下直接抛：

```text
TypeError: Larmias\Validation\ValidateUtils::getSize(): Return value must be of type int|float, string returned
```

实测会触发的组合：

```php
Validator::make(['age' => '100'], ['age' => 'integer|max:20'])->passes();     // TypeError
Validator::make(['age' => '5'],   ['age' => 'numeric|between:10,20']);         // TypeError
Validator::make(['n' => '5.5'],   ['n' => 'float|min:10']);                    // TypeError
Validator::make(['n' => '5'],     ['n' => 'integer|size:5']);                  // TypeError
```

不受影响的情况：值是 `int` / `float`；或者字段没有声明数值类规则（此时按长度比较）。

**规避方式**：验证前把数值字段转成真实数字类型：

```php
$data['age'] = (int)($data['age'] ?? 0);
$validator = Validator::make($data, ['age' => 'integer|max:20']);
```

或者不用 `min` / `max` / `between` / `length` / `size` 校验字符串型数字，改用 `digitsBetween`（只按字符长度）与自定义规则。
:::

### 枚举与字段关系

| 规则 | 说明 |
|---|---|
| `in:a,b,c` | 值必须在列表中 |
| `notIn:a,b,c` | 值不能在列表中 |
| `same:other` | 与另一字段**严格相同**（`===`） |
| `confirm[:other]` | 默认与 `{field}_confirm` 严格相同 |
| `different[:other]` | 与另一字段不同；未指定时对比 `{field}_different` |
| `distinct` | 数组元素去重后数量不变 |

::: warning `in` / `notIn` 是按字符串严格比较的
`ValidateUtils::in()` 的实现是 `in_array((string)$value, $values, true)`，参数侧本来就是字符串，所以：

```php
['f' => true]  + 'in:1,2'   // 通过，(string)true === '1'
['g' => 1.0]   + 'in:1,2'   // 通过，(string)1.0 === '1'
['h' => ' 1']  + 'in:1,2'   // 不通过，带空格
```

布尔 `true` 能通过 `in:1`，这通常不是期望行为，注意配合 `boolean` / `numeric` 先做类型约束。
:::

### 格式

| 规则 | 判定实现 |
|---|---|
| `email` | `FILTER_VALIDATE_EMAIL` |
| `url` | `FILTER_VALIDATE_URL` |
| `ip` | `FILTER_VALIDATE_IP`（IPv4 + IPv6） |
| `macAddr` | `FILTER_VALIDATE_MAC` |
| `mobile` | `/^1[3-9]\d{9}$/` |
| `idCard` | 15/18 位身份证正则 |
| `zip` | `/^\d{6}$/` |
| `date` | `strtotime()` 可解析 |
| `dateFormat:Y-m-d` | `date_parse_from_format()` 无 warning 且无 error |
| `json` | `json_decode()` 后 `json_last_error() === JSON_ERROR_NONE` |
| `uuid` | 1~5 版本 UUID 正则 |
| `regex:/.../` | 不以 `/` 开头且无 `/flags` 结尾时自动包成 `/^...$/` |
| `activeUrl` | `parse_url` 取 host 后 `checkdnsrr()`，**会发起 DNS 查询** |
| `accepted` | `true` / `1` / `'1'` / `'on'` / `'yes'` |

### 文件

| 规则 | 说明 |
|---|---|
| `file` | `$value instanceof SplFileInfo`（上传文件对象满足） |
| `image` | `exif_imagetype()` ∈ `[1,2,3,6]`，即 GIF / JPEG / PNG / BMP；**WebP、SVG 不通过** |
| `fileExt:jpg,png` | 对比扩展名，大小写不敏感 |
| `fileMime:image/jpeg` | `finfo` 检测后与参数比对；检测值转小写，**参数请写小写** |

`fileMime` / `fileExt` 也接受字符串路径；传 `SplFileInfo` 时用 `getPath() + getFilename()` 拼出真实路径。

## 空值语义

这是最容易踩坑的部分。`Validator::passes()` 的两层判断决定了"什么时候跳过规则"：

```php
// 1. 取不到值（字段缺失/为 null）时，是否仍然进入逐规则校验
shouldValidateEmptyField($field, $ruleList)

// 2. 单个规则在该值上是否执行
shouldValidateRule($ruleName, $hasRequired, $value, $nullable)
```

合起来的实际行为：

| 场景 | 结果 |
|---|---|
| 字段有 `required` / `present` | 一定进入校验，缺值时报错 |
| 字段有 `filled` 且数据里存在该键 | 进入校验，空值报错 |
| 字段有 `requiredIf` 且条件命中 | 进入校验 |
| 字段有 `requiredWith` / `requiredWithout` 且条件命中 | 进入校验 |
| 其它情况（如只有 `min:3`、`email`） | 空值/缺值时**跳过**，视为通过 |
| 含 `nullable` 且值为空 | 除 `required*` / `present` / `filled` 外的规则一律跳过（`nullable` 本身恒通过） |

```php
Validator::make(['n' => ''], ['n' => 'min:3|email'])->failException(false)->passes();  // true
Validator::make(['n' => ''], ['n' => 'nullable|min:3'])->passes();                     // true
Validator::make([],             ['n' => 'filled'])->passes();                          // true（字段缺失）
Validator::make([],             ['n' => 'present'])->failException(false)->passes();   // false
```

::: tip `validated()` 会把缺失字段补成 `null`
因为没有触发校验的字段仍会执行 `Arr::set($validateData, $field, $values[0] ?? null)`：

```php
$v = Validator::make(['a' => 1], ['a' => 'required', 'b' => 'min:3'])->failException(false);
$v->passes();
$v->validated();   // ['a' => 1, 'b' => null]
```

`validated()` 不是"只保留请求里出现的字段"，而是"每条规则字段都会出现，值可能为 `null`"。入库前请自行过滤 `null`。
:::

## 错误消息

消息解析顺序（`getValidateMessage()`）：

```text
messages["{$field}.{$ruleName}"]
  → validateMessages[$ruleName]
    → validateMessages['default_message']  （':attribute verification failed'）
  → Str::template() 变量替换
  → trans() 翻译
```

```php
$validator = Validator::make($data, $rules, [
    'email.required' => '邮箱不能为空',
    'email.email' => '邮箱格式不正确',
], [
    'email' => '邮箱',
]);

// 或覆盖规则级默认消息
$validator->validateMessage('min', ':attribute 不能小于 :rule');
$validator->validateMessage([
    'required' => ':attribute 必填',
    'email' => ':attribute 格式不正确',
]);
```

模板变量（`Str::template`，分隔符为 `:`）：

| 变量 | 含义 |
|---|---|
| `:attribute` | `attributes[field]`，未设置时回落到字段名 |
| `:field` | 原始字段名（含 `*`） |
| `:rule` | 规则参数拼接，如 `18` 或 `1,10`；闭包规则为空串 |
| `:0`、`:1` … | 按位置取规则参数 |
| 其它 | 变量不存在时替换为**空字符串** |

::: warning 三个默认消息的坑
1. **别名规则要用规范名做键**：`Rule` 会把 `>` 归一化为 `gt`，消息查找用的是归一化后的名字。所以 `message(['age.>' => ...])` 不生效，必须写 `message(['age.gt' => ...])`。
2. **`confirm` / `different` 的默认消息引用了 `:2`**，而这两个规则最多只有 `:0` 一个参数，`:2` 会被替换成空串，输出成 `"pw out of accord with "`（结尾悬空）。请自定义这两条消息。
3. **`string` 规则的默认消息写错了**，实际是 `':attribute must be numeric'`（源码里与 `numeric` 重复）。校验类型没错，只是文案错，建议覆盖。
:::

## 场景

同一组规则按场景裁剪，三种写法：

```php
// 1. 数组场景：等价于 only()
$validator->scenes([
    'create' => ['name', 'email', 'password'],
    'update' => ['name', 'email'],
]);
$validator->scene('update');

// 2. 闭包场景：可任意修改验证器
$validator->scenes([
    'profile' => function (Validator $validator) {
        $validator->only(['name', 'email'])->append('name', 'min:2');
    },
]);

// 3. 子类方法：scene{Studly}()
class UserValidator extends Validator
{
    public function sceneUpdate(): void
    {
        $this->only(['name', 'email']);
    }
}
```

`hasScene()` 的判断是"`$scenes` 里有这个键 **或** 存在 `scene{Studly}` 方法"；`getScene()` 返回一个闭包，在 `passes()` 开头执行一次。所以：

- `scene()` 可以在 `passes()` 之前任意时刻设置，多次 `passes()` 都会重新执行场景闭包；
- 场景不存在时不报错，只是不裁剪；
- 闭包场景里改的是验证器本身（`only` / `append` / `remove`），这些状态会保留到后续调用。

## 裁剪与增删规则

```php
$validator = Validator::make($data, [
    'name' => 'required|string',
    'email' => 'required|email',
]);

$validator->only(['name']);          // 只验证这些字段
$validator->except(['email']);       // 排除这些字段
$validator->append('name', 'min:3|max:20');   // 追加规则
$validator->remove('name', 'required');       // 移除规则
$validator->remove(['name' => ['required', 'string']]);
```

- `only` 与 `except` 同时存在时，先判 `only` 再判 `except`；
- `append` 会在每次 `passes()` 时合并进**克隆后**的规则集，重复调用 `passes()` 不会叠加重复（已由测试固定）；
- `remove` 只影响执行，不改变 `hasRule()` 的返回值（`hasRule` 查的是原始规则集）。

## 扩展规则

### 实例级 `extend()`

```php
$validator = Validator::make($data, ['number' => 'even'])->failException(false);

$validator->extend('even', function (string $field, mixed $value): bool {
    return is_numeric($value) && $value % 2 === 0;
}, ':attribute 必须是偶数');
```

处理器签名固定为 `($field, $value, ...$ruleArgs)`：

```php
$validator->extend('starts', function ($field, $value, $prefix) {
    // $field = 'name', $value = 'user_1', $prefix = 'user'
    return is_string($value) && str_starts_with($value, $prefix);
});
```

`extend()` 注册在**实例**上，`ValidatorFactory::make()` 每次都返回新实例，所以工厂产出的验证器不会带上你之前注册的规则（未注册时使用会抛 `RuleException: rule is not exists:xxx`）。

### 全局注册

```php
use Larmias\Validation\Validator;

Validator::maker(function (Validator $validator) {
    $validator->extend('even', fn ($f, $v) => is_numeric($v) && $v % 2 === 0, ':attribute 必须是偶数');
});
```

`maker` 回调在 `Validator::__construct()` 末尾执行（规则解析之后），之后创建的验证器都会生效。

### 子类规则方法

```php
class MyValidator extends Validator
{
    protected function validateEven(string $field, mixed $value): bool
    {
        return is_numeric($value) && $value % 2 === 0;
    }
}
```

规则名按 `'validate' . Str::studly($name)` 解析：`requiredIf` → `validateRequiredIf`、`fileMime` → `validateFileMime`、`alphaNum` → `validateAlphaNum`。解析顺序是：

```text
extend 注册的处理器  →  子类的 validateXxx 方法  →  都不存在则抛 RuleException
```

### 闭包规则

数组写法里直接挂闭包：

```php
$rules = [
    'token' => ['required', 'validToken' => function (string $field, mixed $value): bool {
        return $value === 'secret';
    }],
];
```

闭包规则**只接收 `($field, $value)` 两个参数**，规则上的参数不会传进来（这是与 `extend()` 的关键区别）。

## 错误与结果

### `errors()` 结构

```php
[
    'name' => ['name required'],
    'age'  => ['a must be integer', 'min size of age must be 5'],
]
```

以**规则里写的字段名**为键。通配符字段不会展开成具体下标，仍然是 `users.*.email`（见下节）。

### `batch` 的收敛范围

| 配置 | 行为 |
|---|---|
| `batch(false)`（默认） | 遇到第一条失败后停止：后续字段不再校验，同一字段后续规则也不再执行；**但通配符的多个值仍会各报一条** |
| `batch(true)` | 收集所有字段的所有失败规则 |

```php
Validator::make(['a' => 'x'], ['a' => 'integer|min:5'])->failException(false)->passes();
// errors: ['a' => ['a must be integer']]   ← 只报第一条

$v = Validator::make(['ids' => [1,2,2]], ['ids.*' => 'distinct'])->failException(false);
$v->passes();
// errors: ['ids.*' => [3 条相同消息]]      ← 三个值各报一次
```

### `validated()`

只包含**规则里出现过**的字段；失败字段会被移除；通配符字段按原样保留 `*`（详见下一节）。

```php
$v = Validator::make(['a' => 1, 'b' => 2], ['a' => 'required'])->failException(false);
$v->passes();
$v->validated();   // ['a' => 1]，'b' 不在规则里，不返回
```

## 嵌套数组与通配符

```php
$data = [
    'users' => [
        ['name' => 'John', 'email' => 'john@example.com'],
        ['name' => 'Jane', 'email' => 'jane@example.com'],
    ],
];

$rules = [
    'users.*.name' => 'required|string|max:20',
    'users.*.email' => 'required|email',
];
```

`Validator::getDataSet($data, $key)` 的取值规则：

| 规则键 | 取值 |
|---|---|
| `users.*.email` | 逐个取 `users[i]['email']`，缺失补 `null` |
| `list.items.*` | 取 `list.items` 的所有元素（`list.items` 不是数组时返回 `[]`） |
| `groups.*.users.*.id` | 多级通配符，递归展开成扁平数组 |
| `ids.*`（以 `*` 结尾） | 取 `ids` 的值；不是数组时包成 `[$value]` |
| 普通键 | `Arr::get()`，`null` 视为"无值" |

::: danger 通配符的三个限制
1. **错误键不落具体下标**：错误数组的键是 `users.*.email`，不是 `users.0.email` / `users.1.email`，无法直接对应到某一条数据。
2. **`validated()` 结构不可直接使用**：值按 `Arr::set($validateData, 'users.*.name', $values)` 写入，`*` 会作为字面键保留，并且值被聚合成数组：

```php
$v = Validator::make(['users' => [['name' => 'A'], ['name' => 'B']]], [
    'users.*.name' => 'required|string',
])->failException(false);
$v->passes();
$v->validated();   // ['users' => ['*' => ['name' => ['A', 'B']]]]
```

需要用 `validated()` 的结果入库时，请自行按原数据还原，或改用逐条循环验证。
3. **`distinct` + 通配符会对每个元素各报一次错**（同一个数组被检查 N 次），`batch(true)` 下错误数等于元素个数。
:::

## 表单请求 FormRequest

```php
use Larmias\Validation\Request\FormRequest;

class UserFormRequest extends FormRequest
{
    public function getRules(): array
    {
        return [
            'name' => 'required|string|max:20',
            'email' => 'required|email',
            'password' => 'required|string|min:8',
        ];
    }

    public function getMessages(): array
    {
        return ['name.required' => '用户名不能为空'];
    }

    public function getAttributes(): array
    {
        return ['name' => '用户名'];
    }

    public function getScenes(): array
    {
        return [
            'create' => ['name', 'email', 'password'],
            'update' => ['name', 'email'],
        ];
    }
}
```

控制器里类型标注该参数即可：

```php
public function store(UserFormRequest $request)
{
    $validated = $request->validated();
}

public function update(UserFormRequest $request)
{
    $request->scene('update');     // 必须在 validated()/validateResolved() 之前
    return $request->validated();
}
```

### 数据来源

`FormRequest` 继承 `Larmias\HttpServer\Message\Request`：

| 方法 | 内容 |
|---|---|
| `all()` | `route 参数 + query + parsedBody`（**不含上传文件**），后者覆盖前者 |
| `validationData()` | `array_replace_recursive($this->all(), $this->getUploadedFiles())`，即 `all()` 再叠加文件 |

`createDefaultValidator()` 用的是 `validationData()`，所以 FormRequest 里可以直接写 `avatar => 'file|image'`；而下面注解验证用的是 `all()`，拿不到文件。

### 生命周期与状态

```php
protected function getValidatorInstance(): ValidatorInterface
{
    return $this->context->remember($this->getContextValidatorKey(), function () { ... });
}
```

- 验证器**按请求上下文缓存**（key = `spl_object_hash($this) . ':' . 子键`），所以 `scene()` 必须在第一次 `validated()` / `validateResolved()` 之前调用，之后再改场景不生效；
- `FormRequest` 实例本身由容器提供、可被复用，请求数据与场景都存放在 `ContextInterface` 里；
- 自定义创建过程只需实现 `validator()`：

```php
public function validator(ValidatorFactoryInterface $factory, ?string $scene = null): ValidatorInterface
{
    return $factory->make($this->validationData(), ['token' => 'required']);
}
```

::: warning 覆写 `failedValidation()` 在默认路径下不生效
```php
public function validateResolved(): void
{
    $validator = $this->getValidatorInstance();
    if ($validator->fails()) {          // fails() 内部已抛异常
        $this->failedValidation($validator);
    }
}
```

`createDefaultValidator()` 没有关闭 `failException`，`fails()` → `passes()` 会先抛 `ValidatorException`，`failedValidation()` 永远走不到。想自定义失败响应，请：

- 覆写 `validateResolved()`；或
- 在 `validator()` 里返回 `failException(false)` 的验证器，让 `fails()` 正常返回 `true`。
:::

## 注解与中间件

```php
use Larmias\Validation\Annotation\Scene;
use Larmias\Validation\Annotation\Validate;

class UserController
{
    #[Validate(UserValidator::class, scene: 'create', batch: true)]
    public function store() { }

    #[Scene('update')]
    public function update(UserFormRequest $request) { }
}
```

| 注解 | 构造参数 | 说明 |
|---|---|---|
| `Validate` | `(string $validate, ?string $scene = null, bool $batch = false)` | `$validate` 必须是 **`Validator` 子类**的类名；中间件会 `make(..., newInstance: true)` 后判 `instanceof Validator`，不符合则被忽略 |
| `Scene` | `(?string $scene = null)` | 标在方法上，作用于该方法的 `FormRequest`；可重复标注（`IS_REPEATABLE`） |

`Scene` 的场景解析：

```php
$scene = AnnotationCollector::get("{$class}.method.{$method}." . Scene::class)[0] ?? null;
if ($scene) {
    return $scene->scene ?? $method;   // 注解没写 scene 时用方法名
}
return $method;                        // 没有注解时也用方法名
```

也就是说**没有 `Scene` 注解时场景名就是方法名**（`update` 方法的场景是 `update`）。场景在 `getScenes()` 里不存在时不会报错，只是不裁剪规则。

### 中间件的执行条件

```php
$route->group('/api', function ($route) {
    $route->post('/users', [UserController::class, 'store']);
    $route->put('/users/{id}', [UserController::class, 'update']);
})->middleware(ValidationMiddleware::class);
```

`ValidationMiddleware::process()` 依次做：

1. 取 `$request->getAttribute(Dispatched::class)`，**不是 `Dispatched` 实例直接抛 `HttpException`**，因此必须挂在 `routing` 之后、控制器之前；
2. `shouldHandle()`：路由状态必须是 `Dispatcher::FOUND` 且 handler 不是 `Closure`，否则直接放行；
3. 执行方法上的 `Validate` 注解：`data($request->all())` → `scene()` → `batch()` → `failException(true)` → `fails()`；
4. 遍历方法参数类型，凡实现 `ValidatesWhenResolved` 的（`FormRequest`）依次：容器取实例 → `setContainer()` → `scene()` → `validateResolved()`。

注解验证用的是 `$this->request->all()`，**不包含上传文件**；需要文件校验请用 `FormRequest`。

::: tip 注解依赖类扫描
`Validate` / `Scene` 通过 `AnnotationCollector` 读取，注解在应用启动扫描类时（`Di\Annotation`）收集。因此控制器类必须在扫描范围内（按框架约定放在应用目录下）；动态生成或运行期 `eval` 的类不会有注解记录。
:::

## 纯数组场景

不涉及 HTTP、也不想要 FormRequest 时，直接创建验证器，效果完全一致：

```php
$validator = Validator::make($payload, $rules)->failException(false)->batch(true);

if ($validator->fails()) {
    return ['errors' => $validator->errors()];
}
return ['data' => $validator->validated()];
```

在协程/命令行任务里同样适用，验证本身不依赖请求上下文。

## 已知问题与坑（汇总）

| 现象 | 说明 / 规避 |
|---|---|
| `integer\|max:20` 校验 `'100'` 抛 `TypeError` | `getSize()` 返回字符串，类型声明为 `int\|float`；验证前把数值字段强转为 `int` / `float` |
| `string` 规则失败消息是 "must be numeric" | 内置文案错误，`validateMessage('string', ...)` 覆盖 |
| `confirm` / `different` 默认消息结尾悬空 | 默认模板引用 `:2`，实际只有 `:0`；自定义这两条消息 |
| 别名规则的自定义消息不生效 | 用归一化后的名字：`age.gt`，不是 `age.>` |
| 正则含 `\|` 被拆成多条规则 | 把整串放进数组元素：`['regex:/^(a\|b)$/']`，或 `['regex' => ['/^(a\|b)$/']]` |
| 关联写法的值写成字符串不生效 | `['in' => 'a,b']`、`['regex' => '/.../']` 会被当成规则名，值为数组或闭包才行 |
| 同名规则重复只保留最后一条 | `'min:1\|min:10'` → 只有 `min:10`；要两条都生效请拆成不同规则名或换思路 |
| `in` 让 `true` 通过 `in:1` | `in` 内部 `(string)` 比较；先加 `boolean` / `numeric` 限定 |
| `boolean` 不接受 `'yes'` / `'on'` | 用 `accepted` |
| `image` 不认 WebP / SVG | 只支持 GIF / JPEG / PNG / BMP |
| `activeUrl` 会做 DNS 查询 | 阻塞型 IO，协程下注意；离线环境不可用 |
| 通配符错误键含 `*`，不落具体下标 | 自行映射，或逐条循环验证 |
| 通配符 `validated()` 结构是 `['users' => ['*' => [...]]]` | 不要直接入库 |
| `validated()` 给缺失字段塞 `null` | 过滤 `null` 后再使用 |
| `batch(false)` 下通配符仍多报 | `$checkEnd` 只中断规则循环，多值仍逐个检查 |
| `extend()` 注册的规则在工厂新建实例上失效 | 用 `Validator::maker()` 做全局注册 |
| `failedValidation()` 覆写无效 | 默认 `failException` 为 true，`fails()` 已抛异常 |
| 注解与中间件只在 HTTP 路由链上可用 | 中间件强依赖 `Dispatched`；命令行/队列里请直接 `Validator::make()` |

## 与其它组件

- **国际化**：容器存在 `TranslatorInterface` 时自动注入，消息先查原文 key，再查 `validator.{原文}`，可在语言包里集中维护验证文案，见 [国际化](/components/translation)。
- **认证/参数校验**：API 场景推荐 `FormRequest` + `ValidationMiddleware`，把"取参 → 校验 → 场景"收敛在一处。
- **异常响应**：未捕获的 `ValidatorException` 由 [异常处理](/components/exception) 统一转换成 HTTP 响应，可在那里定制 422 结构。
