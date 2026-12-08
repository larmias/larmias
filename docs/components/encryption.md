# 加密组件

加密组件基于 OpenSSL 提供**对称加密**（HKDF 派生密钥 + `openssl_encrypt` + HMAC 完整性校验），只内置一个 `OpenSSL` 驱动。它**不支持 RSA 非对称加密**——配置里的公私钥字段不起作用。

## 安装与配置

### 安装

```bash
composer require larmias/encryption
```

### 配置

在配置文件中设置加密：

```php
// config/encryption.php
return [
    // 默认加密驱动
    'default' => env('ENCRYPT_DEFAULT', 'aes'),
    
    // 加密处理器
    'handlers' => [
        'aes' => [
            'driver' => \Larmias\Encryption\Driver\OpenSSL::class,
            'packer' => \Larmias\Codec\Packer\SecureBase64Packer::class,
            'key' => 'aBigsecret_ofAtleast32Characters',
            'iv' => null,
            'cipher' => 'aes-128-cbc',
            'options' => \OPENSSL_RAW_DATA,
            'digest' => 'SHA512',
        ],
    ],
];
```

::: warning 仅支持对称加密
`OpenSSL` 驱动使用 `key` + `cipher` 做对称加解密，并用 HMAC 校验完整性；没有 RSA 公私钥加解密逻辑。不要按 RSA 方式配置 `private_key` / `public_key`。
:::

## 基本使用

### 加密和解密

```php
use Larmias\Contracts\Encryption\EncryptorInterface;

$encryptor = $container->get(EncryptorInterface::class);

// 加密数据
$encrypted = $encryptor->encrypt('Hello, World!');

// 解密数据
$decrypted = $encryptor->decrypt($encrypted);
```

### 使用指定驱动

```php
use Larmias\Contracts\Encryption\EncryptorInterface;

$encryptor = $container->get(EncryptorInterface::class);

// 使用 AES 驱动
$encrypted = $encryptor->driver('aes')->encrypt('Hello, World!');
$decrypted = $encryptor->driver('aes')->decrypt($encrypted);

// 不传参时用 default 指定的驱动
$encryptor->driver()->encrypt('Hello, World!');
```

## AES 加密

### 基本加密

```php
use Larmias\Contracts\Encryption\EncryptorInterface;

$encryptor = $container->get(EncryptorInterface::class);

// 加密字符串
$data = 'This is a secret message';
$encrypted = $encryptor->encrypt($data);

// 解密字符串
$decrypted = $encryptor->decrypt($encrypted);
```

### 自定义加密参数

```php
// 使用自定义参数加密
$encrypted = $encryptor->encrypt('Hello, World!', [
    'key' => 'custom_key_here',
    'iv' => 'custom_iv_here',
    'cipher' => 'aes-256-cbc',
]);
```

## 密钥管理

### 生成密钥

```php
use Larmias\Contracts\Encryption\EncryptorInterface;

$encryptor = $container->get(EncryptorInterface::class);

// 生成指定长度的随机字节密钥（不传长度时按 cipher 的推荐长度，默认 32）
$key = $encryptor->generateKey(32);
$key = $encryptor->generateKey(16);
$key = $encryptor->generateKey();

// 获取当前驱动配置的 key
$currentKey = $encryptor->getKey();
```

::: warning 二进制密钥
`generateKey()` 内部用 `random_bytes($length)`，返回的是**二进制随机字节**，不是可读的十六进制字符串。把它写入配置或环境变量时需先做编码（如 `bin2hex()` / base64），读取时再解码。
:::

### 密钥存储

```php
// 从环境变量获取密钥
$key = env('ENCRYPTION_KEY');

// 从配置文件获取密钥
$key = config('encryption.handlers.aes.key');

// 使用自定义密钥
$encrypted = $encryptor->encrypt('Hello, World!', ['key' => $key]);
```

## 加密算法

### AES 加密算法

```php
// AES-128-CBC
'cipher' => 'aes-128-cbc',

// AES-192-CBC
'cipher' => 'aes-192-cbc',

// AES-256-CBC
'cipher' => 'aes-256-cbc',

// AES-128-GCM
'cipher' => 'aes-128-gcm',

// AES-256-GCM
'cipher' => 'aes-256-gcm',
```

### 加密流程说明

驱动内部步骤：

1. 用 `hash_hkdf($digest, $key)` 从配置密钥派生出实际加密密钥（默认 `SHA512`）；
2. 按 cipher 生成随机 IV，调用 `openssl_encrypt()`，得到 `IV + 密文`；
3. 对结果计算 HMAC，拼成 `HMAC + IV + 密文`，再经 packer（默认 `SecureBase64Packer`）编码；
4. 解密时反向校验 HMAC（恒定时间比较），失败抛 `EncryptException`，通过后再解密。

因此**不要更换密钥或 cipher** 后还能解旧数据——密文同时绑定了密钥与 HMAC。`options` 默认 `OPENSSL_RAW_DATA`。

## 高级用法

### 加密配置选项

```php
// 完整的加密配置
'handlers' => [
    'aes' => [
        'driver' => \Larmias\Encryption\Driver\OpenSSL::class,
        'packer' => \Larmias\Codec\Packer\SecureBase64Packer::class,
        'key' => 'aBigsecret_ofAtleast32Characters',
        'iv' => null,
        'cipher' => 'aes-256-cbc',
        'options' => \OPENSSL_RAW_DATA,
        'digest' => 'SHA512',
    ],
],
```

### 打包方式

```php
// 可用的打包器（实现 PackerInterface）
'packer' => \Larmias\Codec\Packer\SecureBase64Packer::class,  // 安全的 Base64（默认）
'packer' => \Larmias\Codec\Packer\JsonPacker::class,          // JSON 序列化
'packer' => \Larmias\Codec\Packer\PhpSerializerPacker::class, // PHP serialize 序列化
```

::: warning
`SecureBase64Packer` 会为密文附加签名校验，推荐使用。`JsonPacker` 与 `PhpSerializerPacker` 仅做序列化封装，不含签名，不能替代完整性校验。仓库中没有 `Base64Packer`、`HexPacker`。
:::

### 自定义加密驱动

```php
use Larmias\Contracts\Encryption\EncryptorInterface;

class CustomEncryptor implements EncryptorInterface
{
    public function encrypt(string $data, array $params = []): string
    {
        // 自定义加密逻辑
        return $encryptedData;
    }
    
    public function decrypt(string $data, array $params = []): string
    {
        // 自定义解密逻辑
        return $decryptedData;
    }
    
    public function generateKey(?int $length = null): string
    {
        // 自定义密钥生成逻辑
        return $key;
    }
    
    public function getKey(): string
    {
        // 返回当前密钥
        return $this->key;
    }
}
```