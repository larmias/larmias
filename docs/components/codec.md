# 编解码

编解码组件提供 JSON / XML 转换、URL 安全的 Base64、数据打包器（Packer）与网络帧协议（Protocol），是 HTTP 响应、JSON-RPC、TCP 通信等能力的基础依赖。

## 安装

```bash
composer require larmias/codec
```

## JSON

`Larmias\Codec\Json` 提供静态方法，编码/解码失败统一抛 `InvalidArgumentException`（把底层异常包装后重新抛出）。

```php
use Larmias\Codec\Json;

$json = Json::encode(['name' => '张三', 'age' => 18]);
// {"name":"张三","age":18}

$data = Json::decode($json);        // 默认转关联数组
$obj  = Json::decode($json, false); // 第二个参数 false 返回对象
```

方法签名：

```php
Json::encode(mixed $data, int $flags = JSON_UNESCAPED_UNICODE, int $depth = 512): string
Json::decode(string $json, bool $assoc = true, int $depth = 512, int $flags = 0): mixed
```

::: tip 与接口对象协作
`encode()` 会检查两个契约：
- 实现 `Jsonable` → 调用其 `toJson($flags)`；
- 实现 `Arrayable` → 调用其 `toArray()` 后再编码。

编码时底层强制加上 `JSON_THROW_ON_ERROR`，因此非法数据（如 `INF`）会抛 `InvalidArgumentException` 而不是返回 `false`。
:::

## XML

```php
use Larmias\Codec\Xml;

$xml = Xml::toXml(['user' => ['name' => 'Tom']], root: 'root');
$array = Xml::toArray($xml);
```

- `toXml(mixed $data, ?SimpleXMLElement $parentNode = null, string $root = 'root'): string`
- `toArray(string $xml): array`

## SecureBase64

URL 安全的 Base64 变体：编码时把 `+` → `-`、`/` → `_`，并去掉尾部 `=`；解码时反向还原并补齐 padding。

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
| `JsonPacker` | 底层调用 `Json::encode()` / `Json::decode()`，unpack 返回数组 |
| `PhpSerializerPacker` | 使用 `serialize()` / `unserialize()`，可保留 PHP 类型 |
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

协议实现 `Larmias\Contracts\ProtocolInterface`，它继承 `PackerInterface` 并额外定义 `input(mixed $data): int`（用于判断一帧的长度）。

### FrameProtocol

定长头 + 长度前缀协议，用 4 字节大端序（`N`）表示整帧长度（含头部）：

```php
use Larmias\Codec\Protocol\FrameProtocol;

$protocol = new FrameProtocol();
FrameProtocol::HEADER_SIZE;   // 4
FrameProtocol::HEADER_STRUCT; // 'Nlength'
FrameProtocol::HEADER_PACK;   // 'N'

$packet = $protocol->pack('hello');      // 4 字节长度 + 数据
$length = $protocol->input($packet);     // 整帧长度，数据不足 4 字节时返回 0
$body   = $protocol->unpack($packet);    // 去掉 4 字节头后的内容
```

`input()` 用于 TCP 服务的粘包处理：数据不足 4 字节返回 0，头部非法抛 `RuntimeException('Invalid Header')`。JSON-RPC 组件默认使用此协议。

### TextProtocol

以分隔符（默认换行 `\n`）作为帧边界：

```php
use Larmias\Codec\Protocol\TextProtocol;

$protocol = new TextProtocol();
$protocol->setEof("\r\n");
$protocol->getEof();             // "\r\n"

$packet = $protocol->pack('hi'); // "hi\r\n"
$length = $protocol->input($packet); // 分隔符位置 + 1，找不到返回 0
$body   = $protocol->unpack($packet); // rtrim 掉分隔符
```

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
