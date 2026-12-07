# 验证组件

验证组件用于校验数组数据和 HTTP 请求数据，支持内置规则、自定义规则、场景验证、表单请求验证和注解验证。

## 基本使用

```php
use Larmias\Validation\Validator;

$data = [
    'username' => 'john',
    'email' => 'john@example.com',
    'age' => 25,
];

$rules = [
    'username' => 'required|string|min:3|max:20',
    'email' => 'required|email',
    'age' => 'required|integer|min:18',
];

$validator = Validator::make($data, $rules)
    ->failException(false);

if ($validator->passes()) {
    $validated = $validator->validated();
} else {
    $errors = $validator->errors();
}
```

`passes()` 返回 `true` 表示验证通过，`fails()` 返回 `true` 表示验证失败。默认验证失败会抛出 `ValidatorException`，需要手动读取错误时请先调用 `failException(false)`。

也可以使用构造方法：

```php
$validator = new Validator($data, $rules, $messages, $attributes);
```

## 验证器工厂

```php
use Larmias\Validation\ValidatorFactory;

$factory = new ValidatorFactory();

$validator = $factory->make(
    data: $data,
    rules: $rules,
    messages: [
        'email.required' => '邮箱不能为空',
    ],
    attributes: [
        'email' => '邮箱',
    ],
);
```

## 规则写法

### 字符串写法

```php
$rules = [
    'name' => 'required|string|max:20',
    'age' => 'required|integer|min:18',
];
```

### 数组写法

```php
$rules = [
    'name' => ['required', 'string', 'max:20'],
    'age' => ['required', 'integer', 'min:18'],
    'status' => ['in' => ['enabled', 'disabled']],
];
```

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

## 常用规则

| 规则 | 说明 | 示例 |
| --- | --- | --- |
| `required` | 字段必须存在且不为空 | `name => required` |
| `nullable` | 字段为空时跳过后续非必填规则 | `email => nullable|email` |
| `present` | 字段必须存在，允许为空 | `name => present` |
| `filled` | 字段存在时不能为空 | `name => filled` |
| `requiredIf` | 另一个字段等于指定值时必填 | `tax_no => requiredIf:type,company` |
| `requiredWith` | 任一指定字段存在且非空时必填 | `password_confirm => requiredWith:password` |
| `requiredWithout` | 任一指定字段缺失或为空时必填 | `email => requiredWithout:mobile` |
| `string` | 必须是字符串 | `name => string` |
| `number` | 必须是非负整数字符串 | `code => number` |
| `numeric` | 必须是数字，支持负数和小数 | `price => numeric` |
| `integer` | 必须是整数 | `age => integer` |
| `float` | 必须是浮点数或数字 | `amount => float` |
| `boolean` | 必须是 `true/false/0/1/"0"/"1"` | `enabled => boolean` |
| `array` | 必须是数组 | `tags => array` |
| `alpha` | 只能包含字母 | `name => alpha` |
| `alphaNum` | 只能包含字母和数字 | `code => alphaNum` |
| `alphaDash` | 只能包含字母、数字、下划线和中划线 | `slug => alphaDash` |
| `email` | 必须是有效邮箱 | `email => email` |
| `url` | 必须是有效 URL | `site => url` |
| `ip` | 必须是有效 IP | `client_ip => ip` |
| `date` | 必须是有效日期 | `birthday => date` |
| `dateFormat` | 必须匹配日期格式 | `day => dateFormat:Y-m-d` |
| `mobile` | 必须是手机号 | `mobile => mobile` |
| `idCard` | 必须是身份证号 | `id_card => idCard` |
| `zip` | 必须是邮编格式 | `zip => zip` |
| `macAddr` | 必须是 MAC 地址 | `mac => macAddr` |
| `json` | 必须是 JSON 字符串 | `payload => json` |
| `uuid` | 必须是 UUID | `id => uuid` |

## 大小、范围和比较

`min`、`max`、`between`、`size` 会根据字段类型计算大小：

- 数字字段：配合 `number`、`numeric`、`integer`、`float` 时按数值比较。
- 字符串：按字符串长度比较。
- 数组：按数组元素数量比较。
- 文件：按 KB 比较。

| 规则 | 说明 | 示例 |
| --- | --- | --- |
| `min` | 最小值或最小长度 | `name => min:3` |
| `max` | 最大值或最大长度 | `name => max:20` |
| `between` | 在范围内 | `age => integer|between:18,60` |
| `notBetween` | 不在范围内 | `score => notBetween:0,10` |
| `length` | 长度等于指定值 | `code => length:6` |
| `size` | `length` 的别名语义 | `name => size:4` |
| `digits` | 必须是指定长度的数字 | `code => digits:6` |
| `digitsBetween` | 数字长度必须在范围内 | `code => digitsBetween:4,8` |
| `gt` / `>` | 大于 | `age => >:18` |
| `egt` / `>=` | 大于等于 | `age => >=:18` |
| `lt` / `<` | 小于 | `age => <:60` |
| `elt` / `<=` | 小于等于 | `age => <=:60` |
| `eq` / `=` | 等于 | `status => =:1` |

## 枚举和字段关系

```php
$rules = [
    'status' => 'in:enabled,disabled',
    'role' => 'notIn:root,system',
    'password_confirm' => 'same:password',
    'old_password' => 'different:password',
    'roles' => 'array|distinct',
];
```

| 规则 | 说明 |
| --- | --- |
| `in` | 值必须在指定列表中 |
| `notIn` | 值不能在指定列表中 |
| `same` | 必须与另一个字段严格相同 |
| `confirm` | 默认与 `{field}_confirm` 字段严格相同，也可指定字段 |
| `different` | 必须与另一个字段不同 |
| `distinct` | 数组元素不能重复 |

## 正则、文件和图片

```php
$rules = [
    'phone' => 'regex:/^1[3-9]\d{9}$/',
    'avatar' => 'file|image|fileExt:jpg,png|fileMime:image/jpeg,image/png',
];
```

| 规则 | 说明 |
| --- | --- |
| `regex` | 匹配正则表达式 |
| `file` | 必须是 `SplFileInfo` |
| `image` | 必须是图片文件 |
| `fileExt` | 文件扩展名必须匹配 |
| `fileMime` | 文件 MIME 类型必须匹配 |

## 嵌套数组和通配符

可以使用点语法和 `*` 校验数组列表：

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

多级通配符也支持：

```php
$rules = [
    'groups.*.users.*.id' => 'required|integer',
];
```

## 自定义消息和字段名

```php
$validator = Validator::make(
    data: $data,
    rules: [
        'email' => 'required|email',
    ],
    messages: [
        'email.required' => '邮箱不能为空',
        'email.email' => '邮箱格式不正确',
    ],
    attributes: [
        'email' => '邮箱',
    ],
)->failException(false);
```

也可以覆盖规则默认消息：

```php
$validator->validateMessage('min', ':attribute 不能小于 :rule');

$validator->validateMessage([
    'required' => ':attribute 必填',
    'email' => ':attribute 格式不正确',
]);
```

消息模板支持：

- `:attribute`：字段显示名。
- `:field`：字段原始名称。
- `:rule`：规则参数，例如 `18` 或 `1,10`。
- `:0`、`:1`：规则参数位置。

## 批量验证和异常

默认验证失败会抛出 `ValidatorException`。

```php
use Larmias\Contracts\Validator\ValidatorException;

try {
    Validator::make($data, $rules)->passes();
} catch (ValidatorException $e) {
    $errors = $e->getErrors();
}
```

关闭异常并获取错误：

```php
$validator = Validator::make($data, $rules)
    ->failException(false)
    ->batch(true);

if ($validator->fails()) {
    $errors = $validator->errors();
}
```

`batch(true)` 会收集多个字段错误；`batch(false)` 遇到第一个错误后停止。

## 获取验证后的数据

```php
$validator = Validator::make($data, $rules)
    ->failException(false);

if ($validator->passes()) {
    $validated = $validator->validated();
}
```

失败字段会从 `validated()` 中移除。未调用 `passes()` 或 `fails()` 时，调用 `validated()` 会自动执行验证。

## 追加、移除和筛选规则

```php
$validator = Validator::make($data, [
    'name' => 'required|string',
    'email' => 'required|email',
]);

// 只验证指定字段
$validator->only(['name']);

// 排除指定字段
$validator->except(['email']);

// 追加规则
$validator->append('name', 'min:3|max:20');

// 移除规则
$validator->remove('name', 'required');
```

## 自定义规则

### extend 方法

```php
$validator = Validator::make($data, [
    'number' => 'even',
])->failException(false);

$validator->extend('even', function (string $field, mixed $value): bool {
    return is_numeric($value) && $value % 2 === 0;
}, ':attribute 必须是偶数');
```

自定义处理器会收到当前字段名、字段值和规则参数：

```php
$validator->extend('starts', function (string $field, mixed $value, string $prefix): bool {
    return is_string($value) && str_starts_with($value, $prefix);
});

$rules = [
    'name' => 'starts:user',
];
```

### 闭包规则

数组规则也可以直接传闭包：

```php
$rules = [
    'token' => [
        'required',
        'validToken' => function (string $field, mixed $value): bool {
            return $value === 'secret';
        },
    ],
];
```

## 场景验证

场景可用于不同接口复用同一组规则。

```php
$validator = Validator::make($data, [
    'name' => 'required|string',
    'email' => 'required|email',
    'password' => 'required|string|min:8',
])->failException(false);

$validator->scenes([
    'create' => ['name', 'email', 'password'],
    'update' => ['name', 'email'],
]);

$validator->scene('update');
```

场景也可以使用闭包动态修改验证器：

```php
$validator->scenes([
    'profile' => function (Validator $validator) {
        $validator->only(['name', 'email']);
        $validator->append('name', 'min:2');
    },
]);
```

## 表单请求验证

继承 `FormRequest` 可以把 HTTP 请求验证封装成独立类。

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
        return [
            'name.required' => '用户名不能为空',
            'email.email' => '邮箱格式不正确',
        ];
    }

    public function getAttributes(): array
    {
        return [
            'name' => '用户名',
            'email' => '邮箱',
        ];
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

控制器中使用：

```php
class UserController
{
    public function store(UserFormRequest $request)
    {
        $validated = $request->validated();
    }

    public function update(UserFormRequest $request)
    {
        $request->scene('update');
        $validated = $request->validated();
    }
}
```

如需完全自定义验证器创建过程，可以定义 `validator()` 方法：

```php
use Larmias\Contracts\Validator\ValidatorFactoryInterface;
use Larmias\Contracts\ValidatorInterface;

class UserFormRequest extends FormRequest
{
    public function validator(ValidatorFactoryInterface $factory, ?string $scene = null): ValidatorInterface
    {
        return $factory->make($this->all(), [
            'token' => 'required',
        ]);
    }
}
```

## 注解验证

```php
use Larmias\Validation\Annotation\Validate;
use Larmias\Validation\Annotation\Scene;

class UserController
{
    #[Validate(UserValidate::class, scene: 'create', batch: true)]
    public function store()
    {
        // 验证通过后执行业务逻辑
    }

    #[Scene('update')]
    public function update(UserFormRequest $request)
    {
        // FormRequest 会使用 update 场景
    }
}
```

`ValidationMiddleware` 会处理控制器方法上的 `Validate` 注解，也会处理方法参数中的 `FormRequest`。

```php
use Larmias\Validation\Middleware\ValidationMiddleware;

$route->group('/api', function ($route) {
    $route->post('/users', [UserController::class, 'store']);
    $route->put('/users/{id}', [UserController::class, 'update']);
})->middleware(ValidationMiddleware::class);
```

## 翻译器

如果容器中注册了 `TranslatorInterface`，`ValidatorServiceProvider` 会给验证器注入翻译器。验证消息会先查原始消息 key，再查 `validator.{message}`。

```php
$validator->setTranslator($translator);
```

## 规则行为说明

- 非 `required` 字段为空时，默认跳过后续普通规则。
- `nullable` 用于显式表达“允许空值并跳过后续规则”。
- `present` 校验字段是否存在，不校验是否为空。
- `filled` 只在字段存在时要求非空，字段缺失时通过。
- `requiredIf`、`requiredWith`、`requiredWithout` 会在字段缺失时触发校验。
- `distinct` 适合数组字段，例如 `roles => array|distinct`。
- `same` 是字段对比规则；`=` 是值比较规则。
