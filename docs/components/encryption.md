# 加密组件

加密组件提供了数据加密和解密功能，支持多种加密算法，包括 AES 等对称加密和 RSA 等非对称加密。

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
        
        'rsa' => [
            'driver' => \Larmias\Encryption\Driver\OpenSSL::class,
            'packer' => \Larmias\Codec\Packer\SecureBase64Packer::class,
            'private_key' => '/path/to/private.key',
            'public_key' => '/path/to/public.key',
            'cipher' => 'aes-256-cbc',
        ],
    ],
];
```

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

// 使用 RSA 驱动
$encrypted = $encryptor->driver('rsa')->encrypt('Hello, World!');
$decrypted = $encryptor->driver('rsa')->decrypt($encrypted);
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

// 生成 AES 密钥（32 字节）
$key = $encryptor->generateKey(32);

// 生成 AES 密钥（16 字节）
$key = $encryptor->generateKey(16);

// 获取当前密钥
$currentKey = $encryptor->getKey();
```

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

### 选择合适的加密算法

```php
// 高安全性场景
'cipher' => 'aes-256-gcm',

// 平衡性能和安全性
'cipher' => 'aes-256-cbc',

// 高性能场景
'cipher' => 'aes-128-cbc',
```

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
// 使用不同的打包方式
'packer' => \Larmias\Codec\Packer\SecureBase64Packer::class,
// 或
'packer' => \Larmias\Codec\Packer\Base64Packer::class,
// 或
'packer' => \Larmias\Codec\Packer\HexPacker::class,
```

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