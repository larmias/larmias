# 锁组件

锁组件提供了分布式锁功能，支持 Redis 等存储驱动，用于防止并发问题。

## 安装与配置

### 安装

```bash
composer require larmias/lock
```

### 配置

在配置文件中设置锁：

```php
// config/lock.php
return [
    // 锁驱动
    'driver' => \Larmias\Lock\Driver\Redis::class,
    
    // 锁前缀
    'prefix' => 'lock:',
    
    // 锁过期时间（毫秒）
    'expire' => 30000,
    
    // 等待重试间隔（毫秒）
    'wait_sleep_time' => 30,
    
    // 等待超时时间（毫秒）
    'wait_timeout' => 10000,
];
```

## 基本使用

### 获取锁

```php
use Larmias\Contracts\LockerInterface;
use Larmias\Lock\Key;

$locker = $container->get(LockerInterface::class, [
    'key' => new Key('my_lock', 30000),
]);

// 尝试获取锁
if ($locker->acquire()) {
    try {
        // 执行需要加锁的代码
        echo "Lock acquired, executing critical section...\n";
    } finally {
        // 释放锁
        $locker->release();
    }
} else {
    echo "Failed to acquire lock\n";
}
```

### 使用字符串键名

```php
use Larmias\Contracts\LockerInterface;

$locker = $container->get(LockerInterface::class, [
    'key' => 'my_lock',
]);

// 尝试获取锁
if ($locker->acquire()) {
    try {
        // 执行需要加锁的代码
    } finally {
        // 释放锁
        $locker->release();
    }
}
```

## 阻塞获取锁

### 基本阻塞获取

```php
use Larmias\Contracts\LockerInterface;

$locker = $container->get(LockerInterface::class, [
    'key' => 'my_lock',
]);

// 阻塞获取锁（默认超时时间）
if ($locker->block()) {
    try {
        // 执行需要加锁的代码
    } finally {
        // 释放锁
        $locker->release();
    }
}
```

### 自定义超时时间

```php
use Larmias\Contracts\LockerInterface;

$locker = $container->get(LockerInterface::class, [
    'key' => 'my_lock',
]);

// 阻塞获取锁（自定义超时时间 5 秒）
if ($locker->block(5000)) {
    try {
        // 执行需要加锁的代码
    } finally {
        // 释放锁
        $locker->release();
    }
}
```

## 键管理

### 创建锁键

```php
use Larmias\Lock\Key;

// 创建锁键（默认过期时间）
$key = new Key('my_lock');

// 创建锁键（指定过期时间）
$key = new Key('my_lock', 30000);

// 设置前缀
$key->setPrefix('lock:');

// 获取键名
$keyName = $key->getName();

// 获取过期时间
$expire = $key->getExpire();
```

### 键前缀

```php
use Larmias\Lock\Key;

// 创建带前缀的键
$key = new Key('my_lock');
$key->setPrefix('app:lock:');

// 完整的键名：app:lock:my_lock
echo $key->getName();
```

## 高级用法

### 使用锁防止并发

```php
use Larmias\Contracts\LockerInterface;

$locker = $container->get(LockerInterface::class, [
    'key' => 'order:' . $orderId,
]);

if ($locker->block()) {
    try {
        // 防止重复创建订单
        $order = Order::find($orderId);
        if (!$order) {
            $order = Order::create($orderData);
        }
        return $order;
    } finally {
        $locker->release();
    }
}
```

### 使用锁防止缓存击穿

```php
use Larmias\Contracts\LockerInterface;

$locker = $container->get(LockerInterface::class, [
    'key' => 'cache:' . $cacheKey,
]);

// 先尝试从缓存获取
$data = cache()->get($cacheKey);

if ($data === null) {
    if ($locker->block()) {
        try {
            // 双重检查
            $data = cache()->get($cacheKey);
            if ($data === null) {
                // 从数据库加载
                $data = DB::table('users')->find($userId);
                // 写入缓存
                cache()->set($cacheKey, $data, 3600);
            }
        } finally {
            $locker->release();
        }
    }
}

return $data;
```

### 使用锁防止超卖

```php
use Larmias\Contracts\LockerInterface;

$locker = $container->get(LockerInterface::class, [
    'key' => 'stock:' . $productId,
]);

if ($locker->block()) {
    try {
        $product = Product::find($productId);
        
        if ($product->stock > 0) {
            // 扣减库存
            $product->stock--;
            $product->save();
            
            // 创建订单
            Order::create([
                'product_id' => $productId,
                'user_id' => $userId,
            ]);
            
            return true;
        }
        
        return false;
    } finally {
        $locker->release();
    }
}
```

### 使用锁进行任务调度

```php
use Larmias\Contracts\LockerInterface;

$locker = $container->get(LockerInterface::class, [
    'key' => 'scheduled_task:' . $taskName,
]);

if ($locker->block()) {
    try {
        // 执行定时任务
        $this->executeTask($taskName);
    } finally {
        $locker->release();
    }
}
```

## 锁超时处理

### 设置合理的过期时间

```php
use Larmias\Contracts\LockerInterface;
use Larmias\Lock\Key;

// 根据任务执行时间设置过期时间
$expire = 60000; // 60 秒

$locker = $container->get(LockerInterface::class, [
    'key' => new Key('long_running_task', $expire),
]);

if ($locker->block()) {
    try {
        // 执行长时间运行的任务
        $this->executeLongRunningTask();
    } finally {
        $locker->release();
    }
}
```

### 处理锁获取失败

```php
use Larmias\Contracts\LockerInterface;

$locker = $container->get(LockerInterface::class, [
    'key' => 'critical_resource',
]);

if (!$locker->block(5000)) {
    // 锁获取失败，处理超时情况
    throw new \RuntimeException('Failed to acquire lock within timeout');
}

try {
    // 执行需要加锁的代码
} finally {
    $locker->release();
}
```

## 实际应用

### 限流

```php
use Larmias\Contracts\LockerInterface;

$locker = $container->get(LockerInterface::class, [
    'key' => 'rate_limit:' . $userId,
]);

if ($locker->block()) {
    try {
        $count = redis()->incr('rate_limit:' . $userId);
        
        if ($count === 1) {
            redis()->expire('rate_limit:' . $userId, 60);
        }
        
        if ($count > 100) {
            throw new \RuntimeException('Rate limit exceeded');
        }
        
        // 执行操作
    } finally {
        $locker->release();
    }
}
```

### 分布式任务

```php
use Larmias\Contracts\LockerInterface;

$locker = $container->get(LockerInterface::class, [
    'key' => 'distributed_task:' . $taskId,
]);

if ($locker->block()) {
    try {
        // 检查任务是否已执行
        if (redis()->get('task_completed:' . $taskId)) {
            return;
        }
        
        // 执行任务
        $this->executeTask($taskId);
        
        // 标记任务已完成
        redis()->set('task_completed:' . $taskId, 1);
    } finally {
        $locker->release();
    }
}
```

### 数据库迁移

```php
use Larmias\Contracts\LockerInterface;

$locker = $container->get(LockerInterface::class, [
    'key' => 'database_migration',
]);

if ($locker->block()) {
    try {
        // 执行数据库迁移
        $this->runMigrations();
    } finally {
        $locker->release();
    }
}
```