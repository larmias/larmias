# 国际化组件

国际化组件提供了多语言支持，支持多种语言文件格式（PHP、JSON、YAML），包括语言包加载、翻译、回退语言等功能。

## 安装与配置

### 安装

```bash
composer require larmias/translation
```

### 配置

在配置文件中设置国际化：

```php
// config/translation.php
return [
    // 默认语言
    'locale' => 'zh_CN',
    
    // 回退语言
    'fallback_locale' => 'zh_CN',
    
    // 语言包路径
    'path' => resource_path('lang'),
];
```

## 基本使用

### 翻译文本

```php
use Larmias\Contracts\TranslatorInterface;

$translator = $container->get(TranslatorInterface::class);

// 翻译文本
$message = $translator->trans('messages.welcome');

// 带变量的翻译
$message = $translator->trans('messages.hello', ['name' => 'John']);

// 指定语言翻译
$message = $translator->trans('messages.welcome', [], 'en_US');
```

### 切换语言

```php
use Larmias\Contracts\TranslatorInterface;

$translator = $container->get(TranslatorInterface::class);

// 设置当前语言
$translator->setLocale('en_US');

// 获取当前语言
$locale = $translator->getLocale();

// 设置回退语言
$translator->setFallbackLocale('zh_CN');

// 获取回退语言
$fallbackLocale = $translator->getFallbackLocale();
```

## 语言文件

### PHP 语言文件

```php
// resources/lang/zh_CN/messages.php
return [
    'welcome' => '欢迎',
    'hello' => '你好，:name',
    'goodbye' => '再见',
];

// resources/lang/en_US/messages.php
return [
    'welcome' => 'Welcome',
    'hello' => 'Hello, :name',
    'goodbye' => 'Goodbye',
];
```

### JSON 语言文件

```json
// zh_CN/validation.json
{
    "required": ":attribute 是必填的",
    "email": ":attribute 必须是有效的邮箱地址",
    "min": ":attribute 不能小于 :min"
}
```

```json
// en_US/validation.json
{
    "required": "The :attribute field is required",
    "email": "The :attribute must be a valid email address",
    "min": "The :attribute must be at least :min"
}
```

### YAML 语言文件

```yaml
# zh_CN/errors.yml
not_found: "未找到"
server_error: "服务器错误"
unauthorized: "未授权"
```

```yaml
# en_US/errors.yml
not_found: "Not Found"
server_error: "Server Error"
unauthorized: "Unauthorized"
```

## 语言包分组

### 分组语言包

```php
// zh_CN/user.php
return [
    'profile' => '用户资料',
    'settings' => '设置',
    'logout' => '退出登录',
];

// zh_CN/product.php
return [
    'list' => '商品列表',
    'detail' => '商品详情',
    'price' => '价格',
];
```

### 使用分组翻译

```php
use Larmias\Contracts\TranslatorInterface;

$translator = $container->get(TranslatorInterface::class);

// 使用分组翻译
$profile = $translator->trans('user.profile');
$list = $translator->trans('product.list');
```

## 变量替换

### 基本变量替换

```php
// 语言文件
return [
    'hello' => '你好，:name',
    'welcome' => '欢迎，:name！今天是 :date',
];

// 使用翻译
$message = $translator->trans('messages.hello', ['name' => 'John']);
// 输出：你好，John

$message = $translator->trans('messages.welcome', [
    'name' => 'John',
    'date' => '2024-01-01'
]);
// 输出：欢迎，John！今天是 2024-01-01
```

### 复杂变量替换

```php
// 语言文件
return [
    'order_info' => '订单号：:order，金额：:amount 元',
    'user_info' => '用户：:user，年龄：:age 岁，城市：:city',
];

// 使用翻译
$message = $translator->trans('messages.order_info', [
    'order' => 'ORD-2024-001',
    'amount' => '99.99'
]);
```

## 检查翻译是否存在

```php
use Larmias\Contracts\TranslatorInterface;

$translator = $container->get(TranslatorInterface::class);

// 检查翻译是否存在
if ($translator->has('messages.welcome')) {
    $message = $translator->trans('messages.welcome');
}

// 检查指定语言的翻译是否存在
if ($translator->has('messages.welcome', 'en_US')) {
    $message = $translator->trans('messages.welcome', [], 'en_US');
}
```

## 中间件支持

### 语言切换中间件

```php
use Larmias\Contracts\TranslatorInterface;
use Larmias\Translation\Middleware\TranslateMiddleware;

// 在路由中使用
$router->get('/', function () {
    return view('welcome');
})->middleware(TranslateMiddleware::class);

// 手动设置语言
$translator = $container->get(TranslatorInterface::class);
$translator->setLocale('en_US');
```

## 动态加载语言包

```php
use Larmias\Contracts\TranslatorInterface;

$translator = $container->get(TranslatorInterface::class);

// 加载语言文件
$translator->load('/path/to/lang.php', 'zh_CN');

// 加载语言文件到分组
$translator->load('/path/to/user.php', 'zh_CN', 'user');

// 加载多个语言文件
$translator->load([
    '/path/to/user.php',
    '/path/to/product.php'
], 'zh_CN', 'common');
```

## 回退语言

### 自动回退

当当前语言中找不到翻译时，会自动使用回退语言：

```php
// 设置回退语言
$translator->setFallbackLocale('zh_CN');

// 如果 en_US 中没有 'messages.welcome'，会自动使用 zh_CN 中的翻译
$message = $translator->trans('messages.welcome', [], 'en_US');
```

### 多级回退

```php
// 设置主要语言和回退语言
$translator->setLocale('fr_FR');
$translator->setFallbackLocale('en_US');

// 如果 fr_FR 中没有翻译，会尝试 en_US
$message = $translator->trans('messages.welcome');
```

## 语言文件组织

### 推荐的目录结构

```
resources/
└── lang/
    ├── zh_CN/
    │   ├── messages.php
    │   ├── validation.php
    │   ├── errors.php
    │   ├── user.php
    │   └── product.php
    ├── en_US/
    │   ├── messages.php
    │   ├── validation.php
    │   ├── errors.php
    │   ├── user.php
    │   └── product.php
    └── ja_JP/
        ├── messages.php
        ├── validation.php
        └── errors.php
```

### 语言文件命名规范

- 使用语言代码作为目录名（如 `zh_CN`、`en_US`）
- 使用有意义的文件名（如 `messages.php`、`validation.php`）
- 使用点号分隔命名空间（如 `user.profile`）

## 常见用法

### 表单验证翻译

```php
// zh_CN/validation.php
return [
    'required' => ':attribute 是必填的',
    'email' => ':attribute 必须是有效的邮箱地址',
    'min' => ':attribute 不能小于 :min',
    'max' => ':attribute 不能大于 :max',
    'confirmed' => ':attribute 两次输入不一致',
];

// 使用验证翻译
$validator->make($data, [
    'email' => 'required|email',
    'password' => 'required|min:6|confirmed',
], $translator->trans('validation'));
```

### 错误消息翻译

```php
// zh_CN/errors.php
return [
    'not_found' => '未找到资源',
    'server_error' => '服务器错误',
    'unauthorized' => '未授权',
    'forbidden' => '禁止访问',
];

// 使用错误翻译
$error = $translator->trans('errors.not_found');
```

### 界面文本翻译

```php
// zh_CN/ui.php
return [
    'login' => '登录',
    'register' => '注册',
    'logout' => '退出',
    'submit' => '提交',
    'cancel' => '取消',
    'save' => '保存',
    'delete' => '删除',
];

// 使用界面翻译
$buttonText = $translator->trans('ui.login');
```