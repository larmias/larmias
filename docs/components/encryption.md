# 加密组件

`larmias/encryption` 基于 OpenSSL 提供**对称加密**（密钥派生 + `openssl_encrypt` + HMAC 完整性校验），只内置一个 `OpenSSL` 驱动。它**不支持 RSA 非对称加密**——配置里的公私钥字段不起作用。

## 安装与配置

```bash
composer require larmias/encryption
```

发布配置为 `config/encryption.php`：

```php
use function Larmias\Support\env;

return [
    'default' => env('ENCRYPT_DEFAULT', 'aes'),   // 默认驱动名

    'handlers' => [
        'aes' => [
            'driver' => \Larmias\Encryption\Driver\OpenSSL::class,
            'packer' => \Larmias\Codec\Packer\SecureBase64Packer::class,
            'key' => 'aBigsecret_ofAtleast32Characters',
            'iv' => null,                          // null 时每次随机生成
            'cipher' => 'aes-128-cbc',
            'options' => \OPENSSL_RAW_DATA,
            'digest' => 'SHA512',
        ],
    ],
];
```

::: warning 仅支持对称加密
`OpenSSL` 驱动用 `key` + `cipher` 做对称加解密，并用 HMAC 校验完整性；没有 RSA 公私钥加解密逻辑。不要按 RSA 方式配置 `private_key` / `public_key`。
:::

配置项说明：

| 项 | 说明 |
| --- | --- |
| `key` | 加密密钥，必填；为空时加解密抛 `EncryptException` |
| `cipher` | 加密算法，默认 `aes-128-cbc` |
| `iv` | 初始化向量，`null` 时按 cipher 随机生成 |
| `options` | OpenSSL 选项，默认 `OPENSSL_RAW_DATA` |
| `digest` | 密钥派生与 HMAC 用的摘要算法，默认 `SHA512` |
| `packer` | 密文打包器，默认 `SecureBase64Packer` |

## 基本使用

组件提供 `Larmias\Encryption\Encryptor` 作为门面，构造函数接收容器与配置：

```php
use Larmias\Encryption\Encryptor;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ConfigInterface;

$encryptor = new Encryptor($container, $config);

$encrypted = $encryptor->encrypt('Hello, World!');
$decrypted = $encryptor->decrypt($encrypted);
```

::: warning 接口未预置容器绑定
`EncryptionServiceProvider` 只注册配置发布，没有把 `EncryptorInterface` 绑定到容器。若要通过容器注入，请自行绑定 `EncryptorInterface::class => Encryptor::class`。
:::

### 指定驱动

```php
$encrypted = $encryptor->driver('aes')->encrypt('Hello, World!');
$decrypted = $encryptor->driver('aes')->decrypt($encrypted);

$encryptor->driver()->encrypt('Hello, World!');  // 不传参用 default 指定的驱动
```

驱动按名称懒加载并缓存；名称未配置时抛 `InvalidArgumentException: Encryption driver [xxx] is not configured.`。

### 临时参数

`encrypt()` / `decrypt()` 的第二参数可覆盖配置中的 `key`、`cipher`、`iv`、`options`、`digest`：

```php
$encrypted = $encryptor->encrypt('Hello, World!', [
    'key' => 'custom_key_here',
    'cipher' => 'aes-256-cbc',
]);
$decrypted = $encryptor->decrypt($encrypted, ['key' => 'custom_key_here', 'cipher' => 'aes-256-cbc']);
```

加解密使用的参数必须一致，否则会抛 `EncryptException`。

## 密钥管理

```php
// 生成指定长度的随机字节密钥；不传长度时按 cipher 的推荐长度，默认 32
$key = $encryptor->generateKey(32);
$key = $encryptor->generateKey(16);
$key = $encryptor->generateKey();

// 获取当前驱动配置的 key
$currentKey = $encryptor->getKey();
```

::: warning 二进制密钥
`generateKey()` 用 `random_bytes()` 返回**二进制随机字节**，不是可读的十六进制字符串。写入配置或环境变量时需先编码（如 `bin2hex()` / base64），读取时再解码。
:::

密钥也可从环境变量或配置读取，并通过临时参数传入：

```php
$key = env('ENCRYPTION_KEY');
$key = config('encryption.handlers.aes.key');

$encrypted = $encryptor->encrypt('Hello, World!', ['key' => $key]);
```

## 加密算法

常用的 AES cipher：

| cipher | 密钥长度 | 说明 |
| --- | --- | --- |
| `aes-128-cbc` | 16 | 默认 |
| `aes-256-cbc` | 32 | |
| `aes-128-gcm` | 16 | AEAD 模式 |
| `aes-256-gcm` | 32 | AEAD 模式 |

驱动按 OpenSSL 支持的 cipher 加解密；`generateKey()` 不传长度时，仅上表四种能取到推荐长度，其他 cipher 回落到 32 字节。

## 打包方式

`packer` 是对密文做编码的组件，实现 `PackerInterface`：

```php
'packer' => \Larmias\Codec\Packer\SecureBase64Packer::class,  // URL-safe Base64（默认）
'packer' => \Larmias\Codec\Packer\JsonPacker::class,          // JSON 序列化
'packer' => \Larmias\Codec\Packer\PhpSerializerPacker::class, // PHP serialize 序列化
```

::: warning
`SecureBase64Packer` 只做 URL-safe Base64 编码（`+/=` 转为 `-_`），**不含签名校验**。完整性由 OpenSSL 驱动自身的 HMAC 保证，与 packer 无关。若换成 `JsonPacker` / `PhpSerializerPacker`，HMAC 校验依然存在（它作用于编码前的密文），但密文不再是 Base64 形式。仓库中没有 `Base64Packer`、`HexPacker`。
:::

## 自定义驱动

继承 `Larmias\Encryption\Driver\Driver` 并实现加解密方法，然后在配置中指定驱动类：

```php
use Larmias\Encryption\Driver\Driver;

class CustomDriver extends Driver
{
    public function encrypt(string $data, array $params = []): string
    {
        // 返回密文
    }

    public function decrypt(string $data, array $params = []): string
    {
        // 返回明文
    }

    public function generateKey(?int $length = null): string
    {
        // 生成密钥
    }

    public function getKey(): string
    {
        return $this->config['key'];
    }
}
```

```php
'handlers' => [
    'custom' => [
        'driver' => CustomDriver::class,
        'key' => 'your-key',
    ],
],
```
