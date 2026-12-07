# 缓存

Larmias 提供了强大的缓存系统，支持多种缓存驱动，包括文件缓存、内存缓存和 Redis 缓存，提供了统一的缓存接口和标签功能。

## 安装与配置

### 安装

```bash
composer require larmias/redis
```

### 配置缓存

```php
// config/cache.php

return [
    'default' => 'file',

    'stores' => [
        'file' => [
            'driver' => \Larmias\Cache\Driver\File::class,
            'path' => runtime_path('cache'),
            'expire' => 3600, // 1小时
        ],

        'redis' => [
            'driver' => \Larmias\Cache\Driver\Redis::class,
            'prefix' => 'cache:',
            'tag_prefix' => 'tag:',
            'packer' => \Larmias\Codec\Packer\PhpSerializerPacker::class,
            'expire' => 3600, // 1小时
            'redisName' => 'default',
        ],

        'memory' => [
            'driver' => \Larmias\Cache\Driver\Memory::class,
            'expire' => 3600, // 1小时
        ],
    ],
];
```

## 基本操作

### 设置和获取缓存

```php
use Larmias\Cache\Facade\Cache;

// 设置缓存
Cache::set('key', 'value');
Cache::set('key', 'value', 3600); // 设置过期时间（秒）

// 获取缓存
$value = Cache::get('key');
$value = Cache::get('key', 'default'); // 带默认值

// 检查缓存是否存在
if (Cache::has('key')) {
    // 缓存存在
}
```

### 批量操作

```php
// 批量设置缓存
Cache::setMultiple([
    'key1' => 'value1',
    'key2' => 'value2',
    'key3' => 'value3',
]);

// 批量获取缓存
$values = Cache::getMultiple(['key1', 'key2', 'key3'], 'default');

// 批量删除缓存
Cache::deleteMultiple(['key1', 'key2', 'key3']);
```

### 删除和清空缓存

```php
// 删除指定缓存
Cache::delete('key');

// 清空所有缓存
Cache::clear();
```

### 计数器操作

```php
// 递增
Cache::increment('counter'); // 递增1
Cache::increment('counter', 5); // 递增5

// 递减
Cache::decrement('counter'); // 递减1
Cache::decrement('counter', 5); // 递减5
```

### 记忆缓存

```php
// 记忆缓存，如果缓存不存在则执行闭包并缓存结果
$value = Cache::remember('user:1', function () {
    return User::find(1);
}, 3600);

// 记忆缓存，如果缓存不存在则使用默认值
$value = Cache::remember('settings', function () {
    return [
        'theme' => 'dark',
        'language' => 'zh-CN',
    ];
}, 86400);
```

## 缓存标签

### 使用标签

```php
// 创建带标签的缓存
$taggedCache = Cache::tag(['users', 'profiles']);

// 设置带标签的缓存
$taggedCache->set('user:1', $userData, 3600);
$taggedCache->set('profile:1', $profileData, 3600);

// 记忆带标签的缓存
$userData = $taggedCache->remember('user:1', function () {
    return User::find(1);
}, 3600);
```

### 管理标签

```php
// 获取标签下的所有缓存键
$keys = $taggedCache->items('users');
$keys = $taggedCache->items(['users', 'profiles']);

// 清除指定标签的所有缓存
$taggedCache->clear();
```

## 缓存驱动

### 文件缓存

```php
// 使用文件缓存驱动
$fileCache = $cacheManager->get('file');

// 直接使用文件缓存驱动
$fileDriver = new \Larmias\Cache\Driver\File($container, [
    'path' => '/path/to/cache',
    'expire' => 3600,
]);
```

### Redis 缓存

```php
// 使用 Redis 缓存驱动
$redisCache = $cacheManager->get('redis');

// 直接使用 Redis 缓存驱动
$redisDriver = new \Larmias\Cache\Driver\Redis($container, [
    'prefix' => 'cache:',
    'tag_prefix' => 'tag:',
    'packer' => \Larmias\Codec\Packer\PhpSerializerPacker::class,
    'expire' => 3600,
    'redisName' => 'default',
]);
```

### 内存缓存

```php
// 使用内存缓存驱动
$memoryCache = $cacheManager->get('memory');

// 直接使用内存缓存驱动
$memoryDriver = new \Larmias\Cache\Driver\Memory($container, [
    'expire' => 3600,
]);
```

## 缓存事件

### 监听缓存事件

```php
use Larmias\Cache\Events\CacheRead;
use Larmias\Cache\Events\CacheWrite;
use Larmias\Cache\Events\CacheDelete;
use Larmias\Cache\Events\CacheClear;

// 监听缓存读取事件
$eventDispatcher->addListener(CacheRead::class, function (CacheRead $event) {
    echo "读取缓存: {$event->key}, 结果: " . ($event->hit ? '命中' : '未命中');
});

// 监听缓存写入事件
$eventDispatcher->addListener(CacheWrite::class, function (CacheWrite $event) {
    echo "写入缓存: {$event->key}, 过期时间: {$event->ttl}秒";
});

// 监听缓存删除事件
$eventDispatcher->addListener(CacheDelete::class, function (CacheDelete $event) {
    echo "删除缓存: {$event->key}, 结果: " . ($event->result ? '成功' : '失败');
});

// 监听缓存清空事件
$eventDispatcher->addListener(CacheClear::class, function (CacheClear $event) {
    echo "清空缓存: {$event->driverName}, 结果: " . ($event->result ? '成功' : '失败');
});
```
