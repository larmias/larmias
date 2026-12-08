# 验证码组件

验证码组件（`larmias/captcha`）基于 GD 扩展生成 PNG 图片验证码，支持自定义字符集、尺寸、字体，并提供图片内容的 Base64 输出与验证码哈希。

## 安装与配置

```bash
composer require larmias/captcha
```

该组件依赖 PHP 的 **GD 扩展**（`imagepng` / `imagecreatetruecolor` / `imagettftext` 等函数）。

`CaptchaServiceProvider` 在 `boot()` 中注册配置发布：`publish/captcha.php` → `config/captcha.php`。默认配置：

```php
// config/captcha.php
return [
    'charset' => 'ABCDEFGHKMNPRSTUVWXYZ23456789',
    'width' => 130,
    'height' => 50,
    'length' => 4,
    'font_size' => 20,
    'font' => null,
];
```

| 配置 | 默认值 | 说明 |
| --- | --- | --- |
| `charset` | `ABCDEFGHKMNPRSTUVWXYZ23456789` | 验证码候选字符集（已去掉易混淆的 I/O/0/1） |
| `width` / `height` | `130` / `50` | 图片像素尺寸 |
| `length` | `4` | 验证码字符数 |
| `font_size` | `20` | 字号，仅在无 TTF 字体时的 `imagestring` 分支参与横向间距计算 |
| `font` | `null` | TTF 字体路径；为 `null` 时使用组件自带的 `resources/fonts/captcha.ttf` |

## 生成验证码

### 静态方法 `create()`

```php
use Larmias\Captcha\Captcha;

$result = Captcha::create();                 // 随机生成
$result = Captcha::create('ABCD');           // 指定验证码文本
$result = Captcha::create(null, [            // 临时覆盖配置
    'width' => 150,
    'length' => 6,
]);
```

`create(?string $code = null, ConfigInterface|array|null $config = null): Result` 内部创建实例并调用 `generate()`。

### 实例方法 `generate()`

```php
use Larmias\Captcha\Captcha;

$captcha = new Captcha();                    // 使用默认配置
$captcha = new Captcha(['length' => 6]);     // 传入配置数组
$captcha = new Captcha($config);             // 传入 ConfigInterface，读取 captcha 键

$result = $captcha->generate();
$result = $captcha->generate('ABCD');        // 指定文本
```

构造函数 `Captcha(ConfigInterface|array|null $config = null)`：数组配置会与默认值合并；`ConfigInterface` 会读取 `captcha` 配置段；`null` 用默认配置。

## Result 对象

`generate()` / `create()` 返回 `Larmias\Captcha\Result`，它实现了 `Stringable`：

| 方法 | 说明 |
| --- | --- |
| `getContent(): string` | 图片二进制内容（PNG） |
| `getCode(): string` | 验证码明文文本 |
| `getCodeHash(): string` | 验证码哈希（构造时由 `md5(code + time + 随机数)` 截取 16 位），适合作为存储 key |
| `getMimeType(): string` | `image/png` |
| `toBase64(): string` | 纯 Base64 字符串 |
| `toImageBase64(): string` | 带 `data:image/png;base64,` 前缀的完整 data URI |
| `__toString(): string` | 等价于 `toBase64()` |

::: warning 方法名
`Result` **没有** `getImage()` 方法。取图片内容用 `getContent()`，取可直接用于 `<img src>` 的文本用 `toImageBase64()`。
:::

### 输出到浏览器

```php
use Larmias\Captcha\Captcha;

$result = Captcha::create();

// 直接输出 PNG 二进制（在你的 HTTP 响应对象里设置 Content-Type: image/png）
$content = $result->getContent();   // 二进制内容
$mime = $result->getMimeType();     // image/png

// 或返回 data URI 给前端 <img>
$imgSrc = $result->toImageBase64();
```

### 保存到文件

```php
$result = Captcha::create();
file_put_contents('captcha.png', $result->getContent());
```

## 验证码校验

组件本身**只负责生成图片，不做存储与校验**。你需要自行保存验证码并在提交时比对。典型做法是把 `Result::getCodeHash()` 作为 key 存入缓存，前端回传该 key：

```php
use Larmias\Captcha\Captcha;
use Larmias\Contracts\ConfigInterface;

// 生成：把验证码存缓存，key 用哈希，返回 key 与图片给前端
$result = Captcha::create();
$key = $result->getCodeHash();
$cache->set('captcha:' . $key, $result->getCode(), 300);   // $cache 为 PSR SimpleCache

return [
    'captcha_key' => $key,
    'image' => $result->toImageBase64(),
];

// 校验：按前端回传的 key 取出比对，比对后删除防止复用
$key = $requestBody['captcha_key'] ?? '';
$input = $requestBody['captcha'] ?? '';
$stored = $cache->get('captcha:' . $key);

if ($stored && strcasecmp($stored, $input) === 0) {
    $cache->delete('captcha:' . $key);
    // 验证成功
} else {
    // 验证失败
}
```

校验时注意：验证码通常大小写不敏感（用 `strcasecmp` 或统一转大写比对），且成功/失败后都应使旧验证码失效，避免重复使用。

::: warning 源码缺陷：字符集未被完整使用
当前 `Captcha::getCode()` 用 `mt_rand(0, $this->config['length'])` 取字符索引，而 `length` 是验证码长度（默认 4），不是字符集长度。这导致随机索引只落在 `0..length`，验证码实际只会从 `charset` 的**前 `length + 1` 个字符**中选取（默认配置下只有 `ABCDE`）。若依赖完整字符集或需要更好的随机性，需修改该方法为按 `mb_strlen(charset)` 取索引。
:::
