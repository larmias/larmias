# 编解码

编解码组件提供 JSON / XML 转换、URL 安全的 Base64、数据打包器（Packer）与网络帧协议（Protocol），是 HTTP 响应、JSON-RPC、TCP 通信等能力的基础依赖。

## 安装

```bash
composer require larmias/codec
```

## JSON

`Larmias\Codec\Json` 提供静态方法，编码/解码失败统一抛 `InvalidArgumentException`（底层 `JSON_THROW_ON_ERROR` 抛出的异常会被包装）。

```php
use Larmias\Codec\Json;

$json = Json::encode(['name' => '张三', 'age' => 18]);
// {"name":"张三","age":18}

$data = Json::decode($json);        // 默认转关联数组
$obj  = Json::decode($json, false); // 第二个参数 false 返回对象
```

```php
Json::encode(mixed $data, int $flags = JSON_UNESCAPED_UNICODE, int $depth = 512): string
Json::decode(string $json, bool $assoc = true, int $depth = 512, int $flags = 0): mixed
```

`encode()` 支持契约对象：实现 `Jsonable` 时调用其 `toJson($flags)`，实现 `Arrayable` 时先 `toArray()` 再编码。

## XML

```php
use Larmias\Codec\Xml;

$xml = Xml::toXml(['user' => ['name' => 'Tom']], root: 'root');
$array = Xml::toArray($xml);
```

- `toXml(mixed $data, ?SimpleXMLElement $parentNode = null, string $root = 'root'): string`
- `toArray(string $xml): array`：非法 XML 抛 `InvalidArgumentException: Syntax error.`

## SecureBase64

URL 安全的 Base64 变体：编码时把 `+` → `-`、`/` → `_` 并去掉尾部 `=`，解码时反向还原并补齐 padding。

```php
use Larmias\Codec\SecureBase64;

$encoded = SecureBase64::encode($data);
$decoded = SecureBase64::decode($encoded); // string|false
```

::: warning
`SecureBase64` 只是 URL 安全的 Base64 编码，**不是加密**，也不提供完整性校验。需要防篡改时应使用带签名的方案（如 HMAC）或加密组件。
:::

## 打包器（Packer）

打包器实现 `Larmias\Contracts\PackerInterface`：`pack(mixed $data): string` 与 `unpack(string $data): mixed`。

| 实现 | 说明 |
| --- | --- |
| `JsonPacker` | 调用 `Json::encode()` / `Json::decode()`，unpack 返回数组 |
| `PhpSerializerPacker` | 使用 `serialize()` / `unserialize()`，可保留 PHP 类型；纯数字字符串直接原样返回（兼容旧格式）；非法数据返回 `false` |
| `SecureBase64Packer` | 使用 `SecureBase64` 编解码，`unpack()` 返回 `string\|false` |

```php
use Larmias\Codec\Packer\JsonPacker;

$packer = new JsonPacker();
$payload = $packer->pack(['a' => 1]);
$data = $packer->unpack($payload);
```

::: warning
`PhpSerializerPacker` 的 `unserialize()` 不应处理不可信来源的数据（有对象注入风险）。跨系统通信优先用 `JsonPacker`。
:::

## 帧协议（Protocol）

协议实现 `Larmias\Contracts\ProtocolInterface`，它继承 `PackerInterface` 并额外定义 `input(mixed $data): int`（返回当前帧长度，数据不足返回 `0`）。

### FrameProtocol

定长头 + 长度前缀协议，用 4 字节大端序（`N`）表示**整帧长度（含头部）**：

```php
use Larmias\Codec\Protocol\FrameProtocol;

$protocol = new FrameProtocol();
FrameProtocol::HEADER_SIZE;   // 4
FrameProtocol::HEADER_STRUCT; // 'Nlength'
FrameProtocol::HEADER_PACK;   // 'N'

$packet = $protocol->pack('hello');      // 4 字节长度 + 数据，共 9 字节
$length = $protocol->input($packet);     // 9；数据不足 4 字节时返回 0
$body   = $protocol->unpack($packet);    // 'hello'（去掉 4 字节头）
```

JSON-RPC 组件默认使用此协议。

### TextProtocol

以分隔符（默认换行 `\n`）作为帧边界：

```php
use Larmias\Codec\Protocol\TextProtocol;

$protocol = new TextProtocol();
$protocol->setEof("\r\n");
$protocol->getEof();             // "\r\n"

$packet = $protocol->pack('hi'); // "hi\r\n"
$length = $protocol->input($packet); // 分隔符位置 + 1
$body   = $protocol->unpack($packet); // 去掉尾部分隔符字符
```

::: warning 多字节分隔符的限制
`input()` 固定返回「分隔符位置 + 1」，`unpack()` 用 `rtrim()` 按**字符集合**去除尾部字符。对 `\r\n` 等**多字节分隔符**，两者都不精确：`input()` 返回的长度偏小，`unpack()` 会移除尾部所有 `\r` / `\n` 字符。建议使用默认的单字节 `\n`，或避免依赖多字节分隔符的精确帧长。
:::

## 自定义打包器 / 协议

```php
use Larmias\Contracts\PackerInterface;
use Larmias\Contracts\ProtocolInterface;

class MyPacker implements PackerInterface
{
    public function pack(mixed $data): string { /* ... */ }
    public function unpack(string $data): mixed { /* ... */ }
}

class MyProtocol implements ProtocolInterface
{
    public function input(mixed $data): int { /* 返回本帧长度，数据不足返回 0 */ }
    public function pack(mixed $data): string { /* ... */ }
    public function unpack(string $data): mixed { /* ... */ }
}
```
