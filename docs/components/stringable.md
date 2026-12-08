# 字符串工具

`larmias/stringable` 提供两套工具：`Str` 静态方法集（命名转换、随机串、模板、匹配等）与 `StringBuffer` 可变字符串缓冲区。`Str` 依赖 `macroable`，支持运行时宏扩展。

## 安装

```bash
composer require larmias/stringable
```

## Str 静态方法

```php
use Larmias\Stringable\Str;
```

### 包含与边界判定

```php
Str::contains('Hello World', 'World');              // true
Str::contains('Hello World', ['World', 'Universe']); // true（任一命中）
Str::startsWith('Hello World', 'Hello');            // true
Str::endsWith('Hello World', 'World');              // true
```

三个方法的第二个参数都接受 `string|array`，传数组时任一命中即返回 `true`。均按多字节处理，如 `Str::contains('你好世界', '世界')` 返回 `true`；空字符串 needle 被忽略，返回 `false`。

### 大小写与长度

```php
Str::lower('CAFÉ');            // 'café'
Str::upper('café');            // 'CAFÉ'
Str::length('你好世界');        // 4（按字符数）
Str::substr('你好世界', 0, 2);  // '你好'
```

以上方法均按 UTF-8 字符处理，中文等多字节字符按字符而非字节计数。

### 命名转换

```php
Str::snake('HelloWorld');          // 'hello_world'
Str::snake('HelloWorld', '-');     // 'hello-world'
Str::camel('hello_world');         // 'helloWorld'
Str::studly('hello_world');        // 'HelloWorld'
Str::title('hello world');         // 'Hello World'
```

`snake()` 驼峰转下划线（可自定义分隔符），`camel()` 首字母小写驼峰，`studly()` 首字母大写驼峰。`snake()` / `camel()` / `studly()` 都带静态缓存，同一输入重复调用直接命中；`snake()` 的缓存按分隔符区分。

统一入口 `convertNameByType()` 配合三个常量使用：

```php
Str::convertNameByType('helloWorld', Str::CONVERT_SNAKE);   // 'hello_world'
Str::convertNameByType('hello_world', Str::CONVERT_CAMEL);  // 'helloWorld'
Str::convertNameByType('hello_world', Str::CONVERT_STUDLY); // 'HelloWorld'
// CONVERT_SNAKE = 1, CONVERT_CAMEL = 2, CONVERT_STUDLY = 3
```

传入无效类型时原样返回。

### 随机字符串

```php
Str::random();             // 默认 6 位，大小写字母 + 数字
Str::random(10, 1);        // 10 位纯数字
Str::random(10, 2);        // 10 位大写字母
Str::random(10, 3);        // 10 位小写字母
Str::random(10, 4);        // 10 位常用汉字
Str::random(10, 0, 'XYZ'); // 大小写字母 + 附加字符 XYZ
```

签名 `random(int $length = 6, ?int $type = null, string $addChars = '')`，类型码：

| `$type` | 字符集 |
|---|---|
| `null`（默认） | `ABCDEFGHIJKMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789`（剔除易混淆的 `L` / `O` / `l` / `0` / `1`） |
| `0` | 大小写字母 + `$addChars` |
| `1` | 数字（忽略 `$addChars`） |
| `2` | 大写字母 + `$addChars` |
| `3` | 小写字母 + `$addChars` |
| `4` | 常用汉字集 + `$addChars`，按字符逐位随机 |

### 模板替换

```php
// 默认分隔符 {name}
Str::template('Hello {name}', ['name' => 'Larmias']); // 'Hello Larmias'

// 自定义分隔符
$options = ['open' => '${', 'close' => '}'];
Str::template('Hello ${name}', ['name' => 'John'], $options); // 'Hello John'

// 闭包动态提供变量
Str::template('Hi ${name}', fn ($key) => strtoupper($key), $options); // 'Hi NAME'
```

签名 `template(string $content, array|Closure $vars = [], array $options = ['open' => '{', 'close' => '}'])`：

- 占位符名仅匹配 `\w+`（字母数字下划线）；
- `$vars` 为数组时缺失的键替换为空串，为闭包时回调接收占位符名并返回替换值；
- `$options` 的 `open` / `close` 会被转义，可安全使用 `${` 这类含正则元字符的分隔符。

### 通配符匹配

```php
Str::is('hello*', 'hello world');                 // true
Str::is('library/*', 'library/foo/bar.php');      // true
Str::is(['hello*', 'world*'], 'world peace');     // true（任一模式命中）
Str::is('a.c', 'abc');                            // false（点号是字面量）
```

`is(string|array $pattern, string $value)` 先做全等比较，再把模式里的 `*` 当作通配，其余正则元字符按字面量处理，按整串匹配。传空数组返回 `false`。

### 编码转换

```php
Str::encode('你好世界', 'gbk', 'utf-8'); // 从 UTF-8 转 GBK
```

签名 `encode(string $content, string $encoding = 'utf-8', ?string $fromEncoding = null)`，等价于 `mb_convert_encoding()`。

### 宏扩展

`Str` 使用 `Macroable`，可注册自定义静态方法：

```php
Str::macro('sha256', fn (string $value) => hash('sha256', $value));
Str::sha256('hello');
```

## StringBuffer

`StringBuffer` 是可变字符串缓冲区，实现了 PHP 内置的 `Stringable` 接口。

```php
use Larmias\Stringable\StringBuffer;
use function Larmias\Stringable\str_buffer;

$buf = str_buffer('hello');       // 等价于 new StringBuffer('hello')
$buf->append(' world');           // 追加，返回自身（可链式）
$buf->write('new');               // 覆盖整个缓冲区，返回写入的字符串
$buf->peek(0, 3);                 // 'new'（只读查看，不改变缓冲区）
$buf->take(1, 2);                 // 'ew'（截取并替换缓冲区为 'ew'）
$buf->size();                     // 2
$buf->isEmpty();                  // false
$buf->flush();                    // 清空缓冲区（返回 void）
(string) $buf;                    // ''
```

| 方法 | 说明 |
|---|---|
| `append(string): self` | 追加内容，返回自身（链式） |
| `write(string): string` | **覆盖**缓冲区，返回写入的字符串 |
| `take(int $offset, ?int $length = null): string` | 截取并**替换**缓冲区 |
| `peek(int $offset, ?int $length = null): string` | 只读截取，不改变缓冲区；越界返回空串 |
| `flush(): void` | 清空缓冲区 |
| `isEmpty(): bool` | 是否为空串 |
| `size(): int` | 缓冲区字节数 |
| `toString(): string` / `__toString()` | 返回当前内容 |

::: warning 字节与字符的区别
`size()`、`peek()`、`take()` 的偏移与长度都基于**字节**。对中文等多字节内容，`str_buffer('你好')->size()` 返回 `6` 而不是 `2`；按字符截取请用 `Str::substr()` / `Str::length()`。
:::
