# 验证码组件

验证码组件提供了图形验证码生成功能，支持自定义字符集、尺寸、字体等配置。

## 安装与配置

### 安装

```bash
composer require larmias/captcha
```

### 配置

在配置文件中设置验证码：

```php
// config/captcha.php
return [
    // 字符集
    'charset' => 'ABCDEFGHKMNPRSTUVWXYZ23456789',
    
    // 宽度
    'width' => 130,
    
    // 高度
    'height' => 50,
    
    // 验证码长度
    'length' => 4,
    
    // 字体大小
    'font_size' => 20,
    
    // 字体文件路径
    'font' => null,
];
```

## 基本使用

### 生成验证码

```php
use Larmias\Captcha\Captcha;

$captcha = new Captcha();

// 生成验证码
$result = $captcha->generate();

// 获取验证码图片
$image = $result->getImage();

// 获取验证码文本
$code = $result->getCode();
```

### 使用静态方法

```php
use Larmias\Captcha\Captcha;

// 使用静态方法生成验证码
$result = Captcha::create();

// 获取验证码图片和文本
$image = $result->getImage();
$code = $result->getCode();
```

### 自定义验证码文本

```php
use Larmias\Captcha\Captcha;

$captcha = new Captcha();

// 使用指定的验证码文本
$result = $captcha->generate('ABCD');

// 获取验证码图片
$image = $result->getImage();
```

## 配置选项

### 字符集配置

```php
// 使用大写字母
'charset' => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ',

// 使用数字
'charset' => '0123456789',

// 使用字母和数字
'charset' => 'ABCDEFGHKMNPRSTUVWXYZ23456789',

// 使用自定义字符集
'charset' => '!@#$%^&*()_+',
```

### 尺寸配置

```php
// 小尺寸
'width' => 100,
'height' => 40,

// 大尺寸
'width' => 200,
'height' => 80,

// 自定义尺寸
'width' => 150,
'height' => 60,
```

### 验证码长度

```php
// 4 位验证码
'length' => 4,

// 6 位验证码
'length' => 6,

// 8 位验证码
'length' => 8,
```

### 字体配置

```php
// 使用默认字体
'font' => null,

// 使用自定义字体
'font' => '/path/to/your/font.ttf',

// 使用绝对路径
'font' => '/var/www/html/fonts/captcha.ttf',

// 使用相对路径
'font' => 'resources/fonts/captcha.ttf',
```

## 高级用法

### 动态配置

```php
use Larmias\Captcha\Captcha;

// 使用数组配置
$captcha = new Captcha([
    'charset' => '0123456789',
    'width' => 150,
    'height' => 50,
    'length' => 6,
]);

$result = $captcha->generate();
```

### 使用配置对象

```php
use Larmias\Captcha\Captcha;
use Larmias\Contracts\ConfigInterface;

$config = $container->get(ConfigInterface::class);

// 使用配置对象
$captcha = new Captcha($config);

$result = $captcha->generate();
```

### 自定义字体

```php
use Larmias\Captcha\Captcha;

// 使用自定义字体
$captcha = new Captcha([
    'font' => '/path/to/custom/font.ttf',
]);

$result = $captcha->generate();
```

## 输出验证码

### 输出到浏览器

```php
use Larmias\Captcha\Captcha;

$captcha = new Captcha();
$result = $captcha->generate();

// 设置响应头
header('Content-Type: image/png');

// 输出图片
echo $result->getImage();
```

### 保存到文件

```php
use Larmias\Captcha\Captcha;

$captcha = new Captcha();
$result = $captcha->generate();

// 保存到文件
file_put_contents('captcha.png', $result->getImage());
```

### 返回 Base64

```php
use Larmias\Captcha\Captcha;

$captcha = new Captcha();
$result = $captcha->generate();

// 转换为 Base64
$base64 = base64_encode($result->getImage());
$base64Image = 'data:image/png;base64,' . $base64;
```

## 验证码验证

### Session 存储

```php
use Larmias\Captcha\Captcha;

$captcha = new Captcha();
$result = $captcha->generate();

// 存储到 Session
session()->set('captcha', $result->getCode());

// 验证
$userInput = request()->post('captcha');
$storedCode = session()->get('captcha');

if (strtoupper($userInput) === strtoupper($storedCode)) {
    // 验证成功
} else {
    // 验证失败
}
```

### Redis 存储

```php
use Larmias\Captcha\Captcha;

$captcha = new Captcha();
$result = $captcha->generate();

// 生成唯一标识
$token = uniqid();

// 存储到 Redis
redis()->setex('captcha:' . $token, 300, $result->getCode());

// 返回令牌和图片
return response()->json([
    'token' => $token,
    'image' => 'data:image/png;base64,' . base64_encode($result->getImage()),
]);

// 验证
$token = request()->post('token');
$userInput = request()->post('captcha');
$storedCode = redis()->get('captcha:' . $token);

if (strtoupper($userInput) === strtoupper($storedCode)) {
    // 验证成功
    redis()->del('captcha:' . $token);
} else {
    // 验证失败
}
```