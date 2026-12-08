# 验证码组件

验证码组件（`larmias/captcha`）基于 GD 扩展生成 PNG 图片验证码，可自定义字符集、尺寸与字体，返回图片内容、明文与哈希。

## 安装与配置

```bash
composer require larmias/captcha
```

组件依赖 PHP 的 **GD 扩展**（`ext-gd`），未安装无法生成图片。`CaptchaServiceProvider` 注册配置发布，发布后为 `config/captcha.php`：

```php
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
| `charset` | `ABCDEFGHKMNPRSTUVWXYZ23456789` | 候选字符集（已去掉易混淆的 I/O/0/1） |
| `width` / `height` | `130` / `50` | 图片像素尺寸 |
| `length` | `4` | 验证码字符数 |
| `font_size` | `20` | 仅用于无 TTF 字体时的字符横向间距计算 |
| `font` | `null` | TTF 字体路径；`null` 用组件自带的 `resources/fonts/captcha.ttf`，路径不存在时回退为内置位图字体 |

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

`create(?string $code = null, ConfigInterface|array|null $config = null): Result`：第二参数可传配置数组或 `ConfigInterface`（读取 `captcha` 键），不传用默认配置。

### 实例方法 `generate()`

```php
use Larmias\Captcha\Captcha;

$captcha = new Captcha();                    // 默认配置
$captcha = new Captcha(['length' => 6]);     // 配置数组，与默认值合并
$captcha = new Captcha($config);             // ConfigInterface，读取 captcha 配置段

$result = $captcha->generate();
$result = $captcha->generate('ABCD');        // 指定文本
```

::: warning 指定文本的长度
`generate($code)` / `create($code)` 传入指定文本时，其长度必须 **≥ `length`**。绘制时按 `length` 逐字符取值，文本过短会触发 PHP「字符串偏移越界」警告。
:::

## Result 对象

`generate()` / `create()` 返回 `Larmias\Captcha\Result`，实现了 `Stringable`：

| 方法 | 说明 |
| --- | --- |
| `getContent(): string` | 图片二进制内容（PNG） |
| `getCode(): string` | 验证码明文文本 |
| `getCodeHash(): string` | 验证码哈希（16 位），适合作为存储 key；每次生成都不同 |
| `getMimeType(): string` | `image/png` |
| `toBase64(): string` | 纯 Base64 字符串 |
| `toImageBase64(): string` | 带 `data:image/png;base64,` 前缀的完整 data URI |
| `__toString(): string` | 等价于 `toBase64()` |

::: warning 方法名
`Result` 没有 `getImage()`。取图片内容用 `getContent()`，取可直接用于 `<img src>` 的文本用 `toImageBase64()`。
:::

### 输出到浏览器

```php
$result = Captcha::create();

// 直接输出 PNG 二进制（在响应中设置 Content-Type: image/png）
$content = $result->getContent();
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

组件只负责生成图片，**不做存储与校验**。需自行保存验证码并在提交时比对。典型做法是把 `getCodeHash()` 作为 key 存入缓存，前端回传该 key：

```php
use Larmias\Captcha\Captcha;

// 生成：存缓存，返回 key 与图片给前端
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

验证码通常大小写不敏感（`strcasecmp` 或统一转大写比对），且无论成功失败都应使旧验证码失效，避免重复使用。

::: warning 源码缺陷：字符集未被完整使用
`getCode()` 用 `mt_rand(0, length)` 取字符索引，而 `length` 是验证码长度（默认 4），不是字符集长度。随机索引只落在 `0..length`，因此验证码实际只从 `charset` 的**前 `length + 1` 个字符**中选取（默认配置下仅 `ABCDE`）。若依赖完整字符集或需要更好随机性，需自行替换随机逻辑为按字符集长度取索引。
:::
