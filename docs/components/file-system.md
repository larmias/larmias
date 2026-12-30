# 文件系统

Larmias 里「文件系统」其实包含两套互不重叠的能力：

| 能力 | 命名空间 | 用途 |
|---|---|---|
| 存储抽象 | `Larmias\FileSystem`（`larmias/filesystem`） | 基于 [League\Flysystem](https://flysystem.thephpleague.com/) 统一本地与对象存储，支持多 storage 切换 |
| 本地文件工具 | `Larmias\Support\FileSystem`（`larmias/support`） | 面向本机路径的工具集：读写、原子替换、目录递归、查找、路径解析 |

框架内部（服务发现、类扫描、`phar` 打包、配置发布）使用的是后者；业务里的上传、下载、云存储请使用前者。

`larmias/filesystem` 本身只负责「按配置创建适配器」，返回的 `Filesystem` 就是 Flysystem 原生对象，所有操作 API 遵循 Flysystem 约定：

```text
FileSystemFactory
    │  filesystem.storage.{name}
    ▼
AdapterFactoryInterface::make(array $options)
    │
    ▼
League\Flysystem\FilesystemAdapter   （Local / FTP / OSS / COS / Qiniu / S3 / Memory）
    │
    ▼
League\Flysystem\Filesystem          （统一 API + 路径规范化 + 可见性处理）
```

## 安装

```bash
composer require larmias/filesystem
```

包本身依赖：

```json
{
    "php": ">=8.1",
    "larmias/contracts": "^1.0",
    "larmias/support": "^1.0",
    "league/flysystem": "^2.0|^3.0"
}
```

::: warning 只有 Local 适配器是开箱即用的
`league/flysystem` 主包只带核心与 `LocalAdapterFactory` 所需的 `league/flysystem-local`。其余适配器都要额外安装对应的 Flysystem 适配包和云 SDK，详见下方[内置适配器](#内置适配器)。本文以 Flysystem **3.x** 为准（当前锁定 3.36），2.x 的部分方法签名不同。
:::

## 配置

发布配置 `config/filesystem.php`（模板见 `src/filesystem/publish/filesystem.php`）：

```php
use function Larmias\Support\env;

return [
    'default' => env('FILE_DRIVER', 'local'),
    'storage' => [
        'local' => [
            'driver' => \Larmias\FileSystem\Factory\LocalAdapterFactory::class,
            'root' => __DIR__ . '/../../runtime',
        ],
        'oss' => [
            'driver' => \Larmias\FileSystem\Factory\OssAdapterFactory::class,
            'accessId' => env('OSS_ACCESS_ID'),
            'accessSecret' => env('OSS_ACCESS_SECRET'),
            'bucket' => env('OSS_BUCKET'),
            'endpoint' => env('OSS_ENDPOINT'),
            // 'timeout' => 3600,
            // 'connectTimeout' => 10,
            // 'isCName' => false,
            // 'token' => null,
            // 'proxy' => null,
        ],
    ],
];
```

配置读取自 `filesystem` 键：

| 键 | 说明 |
|---|---|
| `filesystem.default` | `get()` 不传名称时使用的 storage |
| `filesystem.storage.{name}.driver` | 适配器工厂类名，必须实现 `AdapterFactoryInterface`；从容器解析，支持构造函数依赖注入 |
| `filesystem.storage.{name}.*` | 其余键原样交给工厂的 `make(array $options)` |

::: tip 整段 storage 配置同时是 Filesystem 的配置
`FileSystemFactory::get()` 实际执行的是 `new Filesystem($adapter, $options['storage'][$name] ?? [])`，也就是把整个 storage 数组（含 `driver`、`root`）当成 Flysystem 的 `Config`。因此下面的 Flysystem 选项可以直接写在 storage 里，无需改代码：

| 选项 | 说明 |
|---|---|
| `visibility` | 写入时的默认可见性，`public` / `private`，Local 会据此 `chmod` |
| `directory_visibility` | 创建目录时的默认可见性 |
| `retain_visibility` | 复制/移动时是否保留原文件可见性，默认保留 |
| `allow_relative_path_traversal` | 是否允许路径中含 `..`，**默认 `true`**，见下方安全提示 |
| `copy_destination_same_as_source` / `move_destination_same_as_source` | 源与目标相同时的策略：`try` / `fail` / `ignore` |
:::

::: danger 生产环境建议关闭相对路径穿越
Flysystem 3 的 `WhitespacePathNormalizer` 默认 `allow_relative_path_traversal = true`，路径里的 `..` 会被归一化处理而不是拒绝。若路径来自用户输入，请显式配置：

```php
'avatars' => [
    'driver' => \Larmias\FileSystem\Factory\LocalAdapterFactory::class,
    'root' => __DIR__ . '/../public/avatars',
    'allow_relative_path_traversal' => false,
],
```

此时含 `..` 或以 `/` 开头的路径会抛 `League\Flysystem\PathTraversalDetected`。
:::

### 没写配置时的兜底

`FileSystemFactory` 在 `filesystem` 配置完全缺失时会使用内置默认值：

```php
[
    'default' => 'local',
    'storage' => [
        'local' => [
            'driver' => LocalAdapterFactory::class,
            'root' => sys_get_temp_dir(),
        ],
    ],
]
```

也就是落到系统临时目录，**不会报错**。如果发现文件莫名其妙写进了 `%TEMP%`，先检查配置有没有被正确发布与加载。

## 获取 Filesystem 实例

```php
use Larmias\FileSystem\FileSystemFactory;

/** @var FileSystemFactory $factory */
$factory = app()->getContainer()->get(FileSystemFactory::class);

$fs = $factory->get();        // 使用 filesystem.default
$fs = $factory->get('oss');   // 指定 storage
```

| 方法 | 说明 |
|---|---|
| `get(?string $name = null): Filesystem` | 创建并返回 Flysystem `Filesystem` |
| `getAdapter(array $options, string $name): FilesystemAdapter` | 只创建适配器；`$options` 是**完整的 filesystem 配置数组**（含 `storage` 键），不是单个 storage 的配置 |

两个容易踩的点：

1. **`get()` 不缓存实例**。每调用一次都会重新 new 一个适配器和一个 `Filesystem`，同一脚本内多次调用得到的不是同一对象（工厂本身由容器作为共享实例缓存，但产物不会）。需要复用请自己保存变量，热路径上不要反复调用。
2. **`getAdapter()` 的第一个参数是整份配置**。直接传 `config('filesystem')`，而不是 `config('filesystem.storage.local')`：

```php
$adapter = $factory->getAdapter(config('filesystem'), 'local');
```

### 未配置的 storage

```php
$factory->get('nope');
```

会先触发 PHP 警告 `Undefined array key "nope"`，随后抛出：

```text
InvalidArgumentException: file configurations are missing nope options
```

调用前建议用 `config('filesystem.storage.nope')` 判空，或把 storage 名收敛为常量。

## 内置适配器

| 工厂 | 底层适配器 | 必需配置 | 额外依赖 |
|---|---|---|---|
| `LocalAdapterFactory` | `League\Flysystem\Local\LocalFilesystemAdapter` | `root` | 无（`league/flysystem-local` 随主包） |
| `MemoryAdapterFactory` | `League\Flysystem\InMemory\InMemoryFilesystemAdapter` | 无 | `league/flysystem-memory` |
| `FtpAdapterFactory` | `League\Flysystem\Ftp\FtpAdapter` | `host`、`username`、`password` | `league/flysystem-ftp` |
| `OssAdapterFactory` | `Larmias\FileSystem\Adapter\OssAdapter`（包内实现） | `accessId`、`accessSecret`、`bucket` | `aliyuncs/oss-sdk-php` |
| `CosAdapterFactory` | `Overtrue\Flysystem\Cos\CosAdapter` | 由 COS 适配器约定 | `overtrue/flysystem-cos` |
| `QiniuAdapterFactory` | `Overtrue\Flysystem\Qiniu\QiniuAdapter` | `accessKey`、`secretKey`、`bucket`、`domain` | `overtrue/flysystem-qiniu` |
| `S3AdapterFactory` | `League\Flysystem\AwsS3V3\AwsS3V3Adapter` | `bucket_name`、`region`、`credentials` 等 | `league/flysystem-aws-s3-v3`、`aws/aws-sdk-php`、`guzzlehttp/guzzle` |

### Local

```php
'local' => [
    'driver' => \Larmias\FileSystem\Factory\LocalAdapterFactory::class,
    'root' => __DIR__ . '/../../runtime',
],
```

- 只读取 `root`，其余配置项（`writeFlags`、`linkHandling`、`lazyRootCreation` 等）使用 `LocalFilesystemAdapter` 默认值：写入加 `LOCK_EX`、禁止软链接。
- 根目录在构造适配器时自动创建（`lazyRootCreation = false`）；`root` 请用绝对路径，或用 `__DIR__` 拼出绝对路径。
- 需要在 Windows 与 Linux 间共享数据时，路径分隔符交给 Flysystem 的 `PathPrefixer` 处理，业务代码统一用 `/`。

### Memory

```php
'test' => [
    'driver' => \Larmias\FileSystem\Factory\MemoryAdapterFactory::class,
],
```

进程内数组实现，进程结束即消失，不跨进程共享。适合单元测试里替代真实存储。工厂不读取任何配置项，`storage` 里写别的键也不会生效。

### FTP

```php
'ftp' => [
    'driver' => \Larmias\FileSystem\Factory\FtpAdapterFactory::class,
    'host' => env('FTP_HOST'),
    'username' => env('FTP_USER'),
    'password' => env('FTP_PASS'),
    'port' => 21,
    'root' => '/upload',
    'passive' => true,
    'ssl' => false,
    'timeout' => 90,
],
```

工厂把整个 options 交给 `FtpConnectionOptions::fromArray()`，再做一次连接可用性探测（`ConnectivityCheckerThatCanFail` + `NoopCommandConnectivityChecker`），因此字段名必须与 `FtpConnectionOptions` 一致。`driver` 键也在这份数组里，但 `fromArray()` 只读取它认识的字段。

### OSS

```php
'oss' => [
    'driver' => \Larmias\FileSystem\Factory\OssAdapterFactory::class,
    'accessId' => env('OSS_ACCESS_ID'),
    'accessSecret' => env('OSS_ACCESS_SECRET'),
    'bucket' => env('OSS_BUCKET'),
    'endpoint' => env('OSS_ENDPOINT'),
    'timeout' => 3600,       // 默认 3600
    'connectTimeout' => 10,  // 默认 10
    'isCName' => false,      // 默认 false
    'token' => null,         // STS 临时凭证
    'proxy' => null,
],
```

配置项与 `OssClient` 构造参数一一对应，`endpoint` 缺省为 `oss-cn-hangzhou.aliyuncs.com`。该适配器是本包自己实现的 `FilesystemAdapter`，与 Flysystem 的兼容性有限，使用前请阅读[OSS 适配器现状](#oss-适配器现状)。

### COS / 七牛

```php
'cos' => [
    'driver' => \Larmias\FileSystem\Factory\CosAdapterFactory::class,
    'region' => env('COS_REGION'),
    'bucket' => env('COS_BUCKET'),
    'credentials' => [
        'secretId' => env('COS_SECRET_ID'),
        'secretKey' => env('COS_SECRET_KEY'),
    ],
],

'qiniu' => [
    'driver' => \Larmias\FileSystem\Factory\QiniuAdapterFactory::class,
    'accessKey' => env('QINIU_ACCESS_KEY'),
    'secretKey' => env('QINIU_SECRET_KEY'),
    'bucket' => env('QINIU_BUCKET'),
    'domain' => env('QINIU_DOMAIN'),
],
```

- COS：整个 options 原样传给 `new CosAdapter($options)`，具体键以 `overtrue/flysystem-cos` 的文档为准（`driver` 键会被一并传入，适配器忽略未知键）。
- 七牛：四个字段按位置传参，缺任何一个都会抛 `Undefined array key`。

### S3

```php
's3' => [
    'driver' => \Larmias\FileSystem\Factory\S3AdapterFactory::class,
    'bucket_name' => env('S3_BUCKET'),
    'region' => env('S3_REGION', 'us-east-1'),
    'credentials' => [
        'key' => env('S3_KEY'),
        'secret' => env('S3_SECRET'),
    ],
    'endpoint' => env('S3_ENDPOINT'), // 兼容 MinIO 等 S3 协议存储
],
```

`S3AdapterFactory` 会自己构造 `S3Client`，并向 options 注入 `http_handler`：

- 非协程环境：普通 Guzzle handler。
- 协程环境且容器中存在 `ClientFactoryInterface`：使用 `Larmias\Guzzle\Handler\CoroutineHandler`，避免 S3 SDK 的同步 IO 阻塞协程调度器。

因此协程下使用 S3 需要额外安装 `larmias/guzzle`，并且该包未被 `larmias/filesystem` 声明为依赖，需要应用自己 `composer require`。

## 文件操作

返回对象是 Flysystem `Filesystem`，方法签名以 Flysystem 3 为准。**写操作返回 `void` 而非 `bool`**，失败通过异常暴露。

```php
// 写入
$fs->write('demo/hello.txt', 'Hello Larmias');
$fs->write('demo/data.json', $json, ['visibility' => 'public']);

// 读取
$content = $fs->read('demo/hello.txt');

// 流式读写（大文件）
$stream = fopen('/tmp/upload.bin', 'rb');
$fs->writeStream('demo/upload.bin', $stream);   // 内部会先 rewind；流是否被关闭由适配器决定

$readable = $fs->readStream('demo/upload.bin');
stream_copy_to_stream($readable, fopen('/tmp/download.bin', 'wb'));
fclose($readable);
```

| 方法 | 返回 | 说明 |
|---|---|---|
| `write(string $path, string $contents, array $config = [])` | `void` | 覆盖写入 |
| `writeStream(string $path, $resource, array $config = [])` | `void` | 传入 resource，非 resource 抛 `TypeError`；会先 `rewind()`，**不负责关闭流**（OSS 适配器是例外，它会在末尾 `fclose`） |
| `read(string $path)` | `string` | 读取全部内容 |
| `readStream(string $path)` | `resource` | 返回可读流 |
| `delete(string $path)` | `void` | 删除文件 |
| `copy(string $from, string $to, array $config = [])` | `void` | 复制 |
| `move(string $from, string $to, array $config = [])` | `void` | 移动 |
| `createDirectory(string $path, array $config = [])` | `void` | 创建目录 |
| `deleteDirectory(string $path)` | `void` | 递归删除目录 |
| `fileExists(string $path)` | `bool` | 是否文件 |
| `directoryExists(string $path)` | `bool` | 是否目录 |
| `has(string $path)` | `bool` | 文件或目录存在 |

::: tip `write()` 的 `$config` 会与 storage 配置合并
`$config` 逐次覆盖 storage 中同名键，最后以 `League\Flysystem\Config` 传给适配器。常见键：`visibility`、`directory_visibility`、`retain_visibility`；OSS 适配器另外识别 `headers`、`Content-Type`、`Content-Md5`。
:::

## 列举与元信息

```php
use League\Flysystem\StorageAttributes;

// listContents 返回 DirectoryListing，不是数组
foreach ($fs->listContents('demo', true) as $item) {
    /** @var StorageAttributes $item */
    $item->type();       // 'file' | 'dir'
    $item->path();
    $item->isFile();
    $item->lastModified();
}

// 需要数组/过滤时
$files = $fs->listContents('demo', true)
    ->filter(fn (StorageAttributes $item) => $item->isFile())
    ->toArray();

$size = $fs->fileSize('demo/hello.txt');        // int
$mtime = $fs->lastModified('demo/hello.txt');   // int 时间戳
$mime = $fs->mimeType('demo/hello.txt');        // string
```

| 方法 | 返回 | 说明 |
|---|---|---|
| `listContents(string $path, bool $deep = false)` | `DirectoryListing` | 第二参数 `true` 递归；列表懒生成，遍历时才真正调用适配器 |
| `fileSize(string $path)` | `int` | 字节数 |
| `lastModified(string $path)` | `int` | Unix 时间戳 |
| `mimeType(string $path)` | `string` | 适配器无法判断时抛 `UnableToRetrieveMetadata` |
| `checksum(string $path, array $config = [])` | `string` | 需适配器实现校验和提供者，Local 不支持 |

::: warning 旧文档的 `$contents = $fs->listContents(...)` 写法要改
Flysystem 3 起 `listContents()` 返回 `DirectoryListing`（可迭代），不再是 v1 的数组。`foreach` 直接遍历没问题，但 `count()`、`$contents[0]` 这类数组操作会失败，改用 `->toArray()`。
:::

## 可见性与 URL

```php
$fs->setVisibility('demo/hello.txt', 'public');
$visibility = $fs->visibility('demo/hello.txt');   // 'public' | 'private'
```

Local 适配器通过 `PortableVisibilityConverter` 把可见性映射为文件权限位（public → `0644`、private → `0600`，目录另有映射），所以 `visibility` 在本地磁盘上表现为 `chmod` 结果。

生成访问 URL 需要额外的 `PublicUrlGenerator`：

```php
$url = $fs->publicUrl('demo/hello.txt');
// League\Flysystem\UnableToGeneratePublicUrl: No generator was configured
```

`Filesystem::publicUrl()` 在 Flysystem 3 中**存在**，但 `FileSystemFactory` 构造 `Filesystem` 时没有注入 `PublicUrlGenerator`，也没有哪个内置适配器实现该接口（`OssAdapter` 未实现），所以调用一定抛 `UnableToGeneratePublicUrl`；`temporaryUrl()` 同理抛 `UnableToGenerateTemporaryUrl`。

需要 URL 时有两种做法：

```php
// 1. 按存储规则自行拼接
$url = sprintf('%s/%s/%s', rtrim($endpoint, '/'), $bucket, ltrim($path, '/'));

// 2. 自己构造带生成器的 Filesystem（需适配器实现 PublicUrlGenerator）
use League\Flysystem\Filesystem;

$fs = new Filesystem(
    $adapter,
    $config,
    publicUrlGenerator: $myGenerator,   // 实现 League\Flysystem\PublicUrlGenerator
);
```

## 异常处理

Flysystem 的所有异常都实现标记接口 `League\Flysystem\FilesystemException`，统一捕获即可：

```php
use League\Flysystem\FilesystemException;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToWriteFile;

try {
    $fs->write('demo/a.txt', $content);
} catch (UnableToWriteFile $e) {
    // 写入失败，$e->reason() 含底层原因
} catch (FilesystemException $e) {
    // 其余 Flysystem 异常：读、删、列目录、元信息、路径穿越等
}
```

| 异常 | 触发场景 |
|---|---|
| `UnableToReadFile` / `UnableToWriteFile` | 读写失败、目标不可写 |
| `UnableToDeleteFile` / `UnableToDeleteDirectory` | 删除失败 |
| `UnableToListContents` | 列举目录时适配器抛错（`pipeListing()` 包装） |
| `UnableToRetrieveMetadata` | `mimeType()` 等拿不到元信息 |
| `UnableToGeneratePublicUrl` / `UnableToGenerateTemporaryUrl` | 未配置 URL 生成器 |
| `PathTraversalDetected` | `allow_relative_path_traversal = false` 且路径含 `..` |
| `CorruptedPathDetected` | 路径含控制字符 |

## OSS 适配器现状

`Larmias\FileSystem\Adapter\OssAdapter` 是包内唯一的云存储实现，直接封装 `OssClient`。按当前代码（Flysystem 3.36）实测阅读，存在以下限制，生产使用前请确认：

| 问题 | 表现 | 规避 |
|---|---|---|
| `visibility()` 参数错位 | `new FileAttributes($path, null, $aclArray)` 把 ACL 数组传给 `?string $visibility`，`FileAttributes` 声明了 `strict_types`，必抛 `TypeError` | 用 `$client->getObjectAcl()` 取 ACL，不要调 `$fs->visibility()` |
| `lastModified()` 参数错位 | 把 `last-modified` 字符串传给 `?int $lastModified`，同样抛 `TypeError` | 用 `$client->getObjectMeta()` 后自行 `strtotime()` |
| `writeStream()` 异常类未引入 | 传入非 resource 时 `throw UnableToWriteFile::...` 解析到不存在的 `Larmias\FileSystem\Adapter\UnableToWriteFile`，抛 `Error` | 调用方自己保证传 resource；`type` 检查在 `Filesystem::writeStream()` 已有一层 |
| `listContents()` 返回数组 | 逐项是 `['type' => 'file', 'path' => ..., 'size' => ..., 'timestamp' => ...]`，不是 `StorageAttributes`；`filter()` / `sortByPath()` / `toArray()` 中按对象使用会失败 | 直接 `foreach` 取 `$item['path']`；不要用 `StorageAttributes` 类型约束 |
| `writeStream()` 用 `appendObject` 分片 | 每 1MB 一次 append，并按 `$i * $bufferSize` 计算 position；写完后 `fclose()` 掉**调用方传入的流** | 不要复用该流；大文件优先用分片上传 SDK |
| `readStream()` 全量进内存 | 先 `getObject()` 拿到完整字符串，再包成 `php://temp` 资源 | 大文件用 SDK 的流式下载 |
| `directoryExists()` 判定对象 | OSS 无真实目录，用 `doesObjectExist(bucket, path)` 判断，只有 `createObjectDir()` 创建过才有 | 目录语义依赖 `createDirectory()` 先建占位对象 |

结论：OSS 适配器目前适合 `write / read / delete / fileExists / copy / move / listContents(数组形式)` 这类基础操作；元信息与可见性建议直接用 `OssClient`。

## 本地文件工具：Support\FileSystem

`Larmias\Support\FileSystem` 是纯本地路径工具，不依赖 Flysystem，容器可直接解析（无构造函数）：

```php
use Larmias\Support\FileSystem;

$fs = app()->getContainer()->get(FileSystem::class);
```

### 读取

```php
$fs->exists($path);            // file_exists
$fs->missing($path);
$fs->get($path);               // 共享锁读取，文件不存在抛 FileNotFoundException
$fs->get($path, true);         // 第二个参数 true 等价 sharedGet()
$fs->sharedGet($path);

$config = $fs->getRequire($path, ['name' => 'larmias']);   // 提取变量后 require，返回其返回值
$config = $fs->requireOnce($path, ['name' => 'larmias']);

foreach ($fs->lines($path) as $line) {   // SplFileObject + DROP_NEW_LINE
    // 注意：文件末尾换行会产生一个空字符串
}

$fs->hash($path);              // md5_file
```

### 写入

| 方法 | 返回 | 说明 |
|---|---|---|
| `put($path, $contents, $lock = false)` | `bool\|int` | `file_put_contents`，`$lock` 时加 `LOCK_EX` |
| `append($path, $data)` | `bool\|int` | `FILE_APPEND` |
| `prepend($path, $data)` | `bool\|int` | 读全量后拼接重写，文件不存在则直接创建 |
| `replace($path, $content)` | `void` | 写临时文件后 `rename()`，原子替换；会修权限为 `0777 - umask()` |
| `replaceInFile($search, $replace, $path)` | `void` | `str_replace` 后整文件重写 |

```php
$fs->put($path, 'data', true);          // 加锁写
$fs->replace($path, 'new content');     // 原子替换，适合配置文件
$fs->replaceInFile('APP_ENV=local', 'APP_ENV=prod', $path);
```

### 路径与状态

```php
$fs->name('/a/archive.tar.gz');       // archive.tar
$fs->basename('/a/archive.tar.gz');   // archive.tar.gz
$fs->dirname('/a/archive.tar.gz');    // /a
$fs->extension('/a/archive.tar.gz');   // gz
$fs->type($path);                     // file / dir / link
$fs->mimeType($path);                 // finfo 结果
$fs->size($path);                     // int
$fs->lastModified($path);              // int
$fs->chmod($path);                    // '0644'（字符串，带前导 0）
$fs->chmod($path, 0600);              // bool
```

```php
$fs->isFile($p); $fs->isDirectory($p); $fs->isReadable($p); $fs->isWritable($p);
```

### 目录与查找

```php
$fs->glob(__DIR__ . '/*.php');                 // 无匹配返回 false
$fs->files($dir);                              // 顶层文件，SplFileInfo[]，默认忽略点文件
$fs->files($dir, true);                        // 包含点文件
$fs->files([$dirA, $dirB], false, '*.php');    // 多目录 + 文件名模式
$fs->allFiles($dir);                           // 递归所有文件
$fs->directories($dir);                        // 顶层子目录（字符串路径数组）

$fs->makeDirectory($dir, 0755, true);          // 第三个参数 recursive，默认 false
$fs->ensureDirectoryExists($dir, 0755);        // 不存在才创建，无返回值
$fs->copyDirectory($src, $dst);                // 递归复制，失败返回 false
$fs->moveDirectory($src, $dst, true);          // overwrite = true 时先删目标
$fs->deleteDirectory($dir);                    // 递归删除，目录本身也删
$fs->deleteDirectory($dir, true);              // preserve = true，保留空目录
$fs->cleanDirectory($dir);                     // = deleteDirectory($dir, true)
$fs->deleteDirectories($dir);                  // 删除下层所有子目录，空则返回 false
$fs->delete([$a, $b]);                         // 也支持 delete($a, $b, $c)
```

::: warning 递归删除前先确认路径
`deleteDirectory()` / `cleanDirectory()` 没有任何路径白名单校验，传入 `__DIR__` 拼错一层就会清空上级目录。业务代码里请先 `realpath()` 并校验前缀。
:::

### 文件查找器

`Larmias\Support\FileSystem\Finder` 是框架自带的轻量查找器（与 `Symfony\Component\Finder\Finder` 同名但不同实现），通过 `__call` 把驼峰方法名转成下划线配置项：

```php
use Larmias\Support\FileSystem\Finder;

$files = Finder::create()
    ->include([__DIR__ . '/src'])
    ->exclude(['vendor', 'tests'])
    ->includeExt(['php'])
    ->depth(3)
    ->files();          // SplFileInfo[]
```

支持：`include` / `exclude` / `includeFile` / `excludeFile` / `includeExt` / `excludeExt` / `depth`。`include` 里带 `*` 时走 `glob()`，否则走 `FilesystemIterator`；`depth` 只在大于 0 时生效。

## 自定义适配器工厂

实现 `Larmias\FileSystem\Contracts\AdapterFactoryInterface`：

```php
namespace App\FileSystem;

use Larmias\FileSystem\Contracts\AdapterFactoryInterface;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;

class CustomLocalFactory implements AdapterFactoryInterface
{
    public function __construct(private \Larmias\Contracts\ConfigInterface $config)
    {
    }

    public function make(array $options): FilesystemAdapter
    {
        // 工厂由容器解析，可直接注入依赖
        return new LocalFilesystemAdapter(
            $options['root'],
            writeFlags: LOCK_EX,
            lazyRootCreation: true,
        );
    }
}
```

然后把 `storage.{name}.driver` 指向它：

```php
'custom' => [
    'driver' => \App\FileSystem\CustomLocalFactory::class,
    'root' => __DIR__ . '/../storage/uploads',
],
```

工厂通过 `$container->get($driver)` 拿到（默认共享单例），因此构造函数里可以放任意可解析依赖（包括 `ClientFactoryInterface` 这类协程相关对象）；`S3AdapterFactory` 构造时只注入容器，创建适配器时再从容器读取 `CoroutineInterface` / `ClientFactoryInterface`。

## 使用建议

- **本地存储**：`root` 指向 `runtime` 或 `public` 下的独立子目录，不要直接用项目根目录，避免 `deleteDirectory()` 误伤。
- **云存储**：先用 `Local`/`Memory` 把业务逻辑跑通，再替换 `driver`；适配器差异集中在元信息与目录语义上。
- **路径**：统一用 `/` 分隔、不要拼接用户原始输入；必要时开启 `allow_relative_path_traversal = false`。
- **大文件**：不要用 `read()`；`writeStream()` 在 OSS 下会按 1MB 分片 append 并关闭传入流，需要多次写入请重新打开流。
- **实例复用**：`$factory->get()` 每次都新建，单次请求内取一次存到属性/容器即可。

相关组件：[缓存](/components/cache) 的 File 驱动用于键值缓存，与本文的文件存储是两套独立实现，不要把缓存文件放进可公开访问的目录。
