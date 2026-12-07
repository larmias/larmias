# 文件系统组件

文件系统组件提供了统一的文件操作接口，支持多种存储驱动（本地、FTP、OSS、COS、七牛云、S3、内存等）。

## 安装与配置

### 安装

```bash
composer require larmias/filesystem
```

### 配置

在配置文件中设置文件系统：

```php
// config/filesystem.php
return [
    // 默认驱动
    'default' => 'local',
    
    // 存储配置
    'storage' => [
        'local' => [
            'driver' => \Larmias\FileSystem\Factory\LocalAdapterFactory::class,
            'root' => storage_path('app'),
        ],
        
        'ftp' => [
            'driver' => \Larmias\FileSystem\Factory\FtpAdapterFactory::class,
            'host' => 'ftp.example.com',
            'username' => 'username',
            'password' => 'password',
            'port' => 21,
            'root' => '/public',
            'passive' => true,
            'ssl' => false,
            'timeout' => 30,
        ],
        
        'oss' => [
            'driver' => \Larmias\FileSystem\Factory\OssAdapterFactory::class,
            'access_key' => env('OSS_ACCESS_KEY'),
            'secret_key' => env('OSS_SECRET_KEY'),
            'bucket' => env('OSS_BUCKET'),
            'endpoint' => env('OSS_ENDPOINT'),
            'prefix' => '',
        ],
        
        'cos' => [
            'driver' => \Larmias\FileSystem\Factory\CosAdapterFactory::class,
            'secret_id' => env('COS_SECRET_ID'),
            'secret_key' => env('COS_SECRET_KEY'),
            'region' => env('COS_REGION'),
            'bucket' => env('COS_BUCKET'),
            'app_id' => env('COS_APP_ID'),
            'prefix' => '',
        ],
        
        'qiniu' => [
            'driver' => \Larmias\FileSystem\Factory\QiniuAdapterFactory::class,
            'access_key' => env('QINIU_ACCESS_KEY'),
            'secret_key' => env('QINIU_SECRET_KEY'),
            'bucket' => env('QINIU_BUCKET'),
            'domain' => env('QINIU_DOMAIN'),
            'prefix' => '',
        ],
        
        's3' => [
            'driver' => \Larmias\FileSystem\Factory\S3AdapterFactory::class,
            'access_key' => env('S3_ACCESS_KEY'),
            'secret_key' => env('S3_SECRET_KEY'),
            'region' => env('S3_REGION'),
            'bucket' => env('S3_BUCKET'),
            'endpoint' => env('S3_ENDPOINT'),
            'prefix' => '',
        ],
        
        'memory' => [
            'driver' => \Larmias\FileSystem\Factory\MemoryAdapterFactory::class,
        ],
    ],
];
```

## 基本使用

### 获取文件系统实例

```php
use Larmias\FileSystem\FileSystemFactory;

$factory = $container->get(FileSystemFactory::class);

// 获取默认文件系统
$filesystem = $factory->get();

// 获取指定驱动的文件系统
$filesystem = $factory->get('oss');
```

### 文件写入

```php
use Larmias\FileSystem\FileSystemFactory;

$filesystem = $container->get(FileSystemFactory::class)->get();

// 写入文件
$filesystem->write('path/to/file.txt', 'Hello, World!');

// 追加内容
$filesystem->write('path/to/file.txt', 'New content', ['visibility' => 'public']);
```

### 文件读取

```php
use Larmias\FileSystem\FileSystemFactory;

$filesystem = $container->get(FileSystemFactory::class)->get();

// 读取文件内容
$content = $filesystem->read('path/to/file.txt');

// 读取文件流
$stream = $filesystem->readStream('path/to/file.txt');
```

### 文件删除

```php
use Larmias\FileSystem\FileSystemFactory;

$filesystem = $container->get(FileSystemFactory::class)->get();

// 删除文件
$filesystem->delete('path/to/file.txt');

// 批量删除
$filesystem->delete(['file1.txt', 'file2.txt']);
```

## 本地存储

### 基本配置

```php
'local' => [
    'driver' => \Larmias\FileSystem\Factory\LocalAdapterFactory::class,
    'root' => storage_path('app'),
],
```

### 使用本地存储

```php
use Larmias\FileSystem\FileSystemFactory;

$filesystem = $container->get(FileSystemFactory::class)->get('local');

// 写入文件
$filesystem->write('uploads/file.txt', 'content');

// 读取文件
$content = $filesystem->read('uploads/file.txt');

// 删除文件
$filesystem->delete('uploads/file.txt');
```

## FTP 存储

### 基本配置

```php
'ftp' => [
    'driver' => \Larmias\FileSystem\Factory\FtpAdapterFactory::class,
    'host' => 'ftp.example.com',
    'username' => 'username',
    'password' => 'password',
    'port' => 21,
    'root' => '/public',
    'passive' => true,
    'ssl' => false,
    'timeout' => 30,
],
```

### 使用 FTP 存储

```php
use Larmias\FileSystem\FileSystemFactory;

$filesystem = $container->get(FileSystemFactory::class)->get('ftp');

// 上传文件
$filesystem->write('remote/file.txt', 'content');

// 下载文件
$content = $filesystem->read('remote/file.txt');

// 删除文件
$filesystem->delete('remote/file.txt');
```

## OSS 存储

### 基本配置

```php
'oss' => [
    'driver' => \Larmias\FileSystem\Factory\OssAdapterFactory::class,
    'access_key' => env('OSS_ACCESS_KEY'),
    'secret_key' => env('OSS_SECRET_KEY'),
    'bucket' => env('OSS_BUCKET'),
    'endpoint' => env('OSS_ENDPOINT'),
    'prefix' => '',
],
```

### 使用 OSS 存储

```php
use Larmias\FileSystem\FileSystemFactory;

$filesystem = $container->get(FileSystemFactory::class)->get('oss');

// 上传文件
$filesystem->write('uploads/file.txt', 'content');

// 读取文件
$content = $filesystem->read('uploads/file.txt');

// 删除文件
$filesystem->delete('uploads/file.txt');

// 获取文件 URL
$url = $filesystem->publicUrl('uploads/file.txt');
```

## COS 存储

### 基本配置

```php
'cos' => [
    'driver' => \Larmias\FileSystem\Factory\CosAdapterFactory::class,
    'secret_id' => env('COS_SECRET_ID'),
    'secret_key' => env('COS_SECRET_KEY'),
    'region' => env('COS_REGION'),
    'bucket' => env('COS_BUCKET'),
    'app_id' => env('COS_APP_ID'),
    'prefix' => '',
],
```

### 使用 COS 存储

```php
use Larmias\FileSystem\FileSystemFactory;

$filesystem = $container->get(FileSystemFactory::class)->get('cos');

// 上传文件
$filesystem->write('uploads/file.txt', 'content');

// 读取文件
$content = $filesystem->read('uploads/file.txt');

// 删除文件
$filesystem->delete('uploads/file.txt');
```

## 七牛云存储

### 基本配置

```php
'qiniu' => [
    'driver' => \Larmias\FileSystem\Factory\QiniuAdapterFactory::class,
    'access_key' => env('QINIU_ACCESS_KEY'),
    'secret_key' => env('QINIU_SECRET_KEY'),
    'bucket' => env('QINIU_BUCKET'),
    'domain' => env('QINIU_DOMAIN'),
    'prefix' => '',
],
```

### 使用七牛云存储

```php
use Larmias\FileSystem\FileSystemFactory;

$filesystem = $container->get(FileSystemFactory::class)->get('qiniu');

// 上传文件
$filesystem->write('uploads/file.txt', 'content');

// 读取文件
$content = $filesystem->read('uploads/file.txt');

// 删除文件
$filesystem->delete('uploads/file.txt');

// 获取文件 URL
$url = $filesystem->publicUrl('uploads/file.txt');
```

## S3 存储

### 基本配置

```php
's3' => [
    'driver' => \Larmias\FileSystem\Factory\S3AdapterFactory::class,
    'access_key' => env('S3_ACCESS_KEY'),
    'secret_key' => env('S3_SECRET_KEY'),
    'region' => env('S3_REGION'),
    'bucket' => env('S3_BUCKET'),
    'endpoint' => env('S3_ENDPOINT'),
    'prefix' => '',
],
```

### 使用 S3 存储

```php
use Larmias\FileSystem\FileSystemFactory;

$filesystem = $container->get(FileSystemFactory::class)->get('s3');

// 上传文件
$filesystem->write('uploads/file.txt', 'content');

// 读取文件
$content = $filesystem->read('uploads/file.txt');

// 删除文件
$filesystem->delete('uploads/file.txt');

// 获取文件 URL
$url = $filesystem->publicUrl('uploads/file.txt');
```

## 内存存储

### 基本配置

```php
'memory' => [
    'driver' => \Larmias\FileSystem\Factory\MemoryAdapterFactory::class,
],
```

### 使用内存存储

```php
use Larmias\FileSystem\FileSystemFactory;

$filesystem = $container->get(FileSystemFactory::class)->get('memory');

// 写入文件
$filesystem->write('file.txt', 'content');

// 读取文件
$content = $filesystem->read('file.txt');

// 删除文件
$filesystem->delete('file.txt');
```

## 目录操作

### 创建目录

```php
// 创建目录
$filesystem->createDirectory('path/to/directory');

// 递归创建目录
$filesystem->createDirectory('path/to/nested/directory', ['visibility' => 'public']);
```

### 删除目录

```php
// 删除目录
$filesystem->deleteDirectory('path/to/directory');

// 递归删除目录
$filesystem->deleteDirectory('path/to/nested/directory');
```

### 列出目录

```php
// 列出目录内容
$contents = $filesystem->listContents('path/to/directory');

// 递归列出目录内容
$contents = $filesystem->listContents('path/to/directory', true);
```

## 文件操作

### 检查文件是否存在

```php
// 检查文件是否存在
$exists = $filesystem->fileExists('path/to/file.txt');

// 检查目录是否存在
$exists = $filesystem->directoryExists('path/to/directory');
```

### 获取文件信息

```php
// 获取文件大小
$size = $filesystem->fileSize('path/to/file.txt');

// 获取文件最后修改时间
$timestamp = $filesystem->lastModified('path/to/file.txt');

// 获取文件 MIME 类型
$mimeType = $filesystem->mimeType('path/to/file.txt');
```

### 复制和移动文件

```php
// 复制文件
$filesystem->copy('from/file.txt', 'to/file.txt');

// 移动文件
$filesystem->move('from/file.txt', 'to/file.txt');
```