# Redis 组件

Redis 组件提供了对 Redis 数据库的完整支持，包括连接池、代理模式、事件系统和多种配置选项。

## 安装与配置

### 安装

```bash
composer require larmias/redis
```

### 配置

在配置文件中设置 Redis 连接信息：

```php
// config/redis.php
return [
    'default' => [
        'host' => '127.0.0.1',
        'port' => 6379,
        'password' => '',
        'database' => 0,
        'pool' => [
            'min_connections' => 1,
            'max_connections' => 10,
            'connect_timeout' => 10.0,
            'wait_timeout' => 3.0,
            'heartbeat' => -1,
            'max_idle_time' => 60.0,
        ],
    ],
    
    'cache' => [
        'host' => '127.0.0.1',
        'port' => 6379,
        'password' => '',
        'database' => 1,
        'pool' => [
            'min_connections' => 1,
            'max_connections' => 5,
        ],
    ],
];
```

## 基本使用

### 获取 Redis 实例

```php
use Larmias\Redis\Redis;

$redis = $container->get(Redis::class);

// 设置值
$redis->set('key', 'value');

// 获取值
$value = $redis->get('key');

// 删除键
$redis->del('key');
```

### 使用指定连接

```php
use Larmias\Redis\Redis;

$redis = $container->get(Redis::class);

// 使用默认连接
$redis->set('default_key', 'value');

// 使用 cache 连接
$redis->name = 'cache';
$redis->set('cache_key', 'value');
```

## 连接池配置

### 连接池参数

```php
return [
    'default' => [
        'host' => '127.0.0.1',
        'port' => 6379,
        'pool' => [
            'min_connections' => 1,           // 最小连接数
            'max_connections' => 10,          // 最大连接数
            'connect_timeout' => 10.0,         // 连接超时时间（秒）
            'wait_timeout' => 3.0,             // 等待连接超时时间（秒）
            'heartbeat' => -1,                // 心跳检测时间（秒），-1 表示不检测
            'max_idle_time' => 60.0,          // 最大空闲时间（秒）
        ],
    ],
];
```

### 连接池使用

```php
use Larmias\Redis\RedisPool;

$pool = $container->get(RedisPool::class);

// 从连接池获取连接
$connection = $pool->getConnection();

try {
    // 使用连接执行 Redis 操作
    $connection->set('key', 'value');
    $value = $connection->get('key');
    
    // 执行事务
    $connection->multi();
    $connection->set('key1', 'value1');
    $connection->set('key2', 'value2');
    $connection->exec();
    
} finally {
    // 释放连接回连接池
    $pool->releaseConnection($connection);
}
```

## 数据类型操作

### 字符串（String）

```php
use Larmias\Redis\Redis;

$redis = $container->get(Redis::class);

// 设置值
$redis->set('name', 'John');

// 获取值
$name = $redis->get('name');

// 设置带过期时间的值
$redis->set('token', 'abc123', 3600);

// 批量设置
$redis->mset([
    'key1' => 'value1',
    'key2' => 'value2',
]);

// 批量获取
$values = $redis->mget(['key1', 'key2']);

// 自增
$redis->incr('counter');

// 自增指定值
$redis->incrBy('counter', 5);

// 自减
$redis->decr('counter');

// 自减指定值
$redis->decrBy('counter', 3);

// 检查键是否存在
$exists = $redis->exists('name');

// 设置过期时间
$redis->expire('name', 3600);

// 获取剩余过期时间
$ttl = $redis->ttl('name');
```

### 哈希（Hash）

```php
use Larmias\Redis\Redis;

$redis = $container->get(Redis::class);

// 设置哈希字段
$redis->hSet('user:1', 'name', 'John');
$redis->hSet('user:1', 'email', 'john@example.com');

// 获取哈希字段
$name = $redis->hGet('user:1', 'name');

// 获取所有哈希字段
$user = $redis->hGetAll('user:1');

// 批量设置哈希字段
$redis->hMSet('user:2', [
    'name' => 'Jane',
    'email' => 'jane@example.com',
]);

// 批量获取哈希字段
$fields = $redis->hMGet('user:2', ['name', 'email']);

// 获取所有字段名
$fields = $redis->hKeys('user:1');

// 获取所有字段值
$values = $redis->hVals('user:1');

// 删除哈希字段
$redis->hDel('user:1', 'email');

// 检查字段是否存在
$exists = $redis->hExists('user:1', 'name');

// 获取哈希字段数量
$count = $redis->hLen('user:1');
```

### 列表（List）

```php
use Larmias\Redis\Redis;

$redis = $container->get(Redis::class);

// 从左侧推入元素
$redis->lPush('tasks', 'task1');
$redis->lPush('tasks', 'task2');

// 从右侧推入元素
$redis->rPush('tasks', 'task3');

// 从左侧弹出元素
$task = $redis->lPop('tasks');

// 从右侧弹出元素
$task = $redis->rPop('tasks');

// 获取列表长度
$length = $redis->lLen('tasks');

// 获取列表范围内的元素
$tasks = $redis->lRange('tasks', 0, -1);

// 获取指定索引的元素
$task = $redis->lIndex('tasks', 0);

// 设置指定索引的元素
$redis->lSet('tasks', 0, 'new_task');

// 删除指定值的元素
$redis->lRem('tasks', 'task1', 1);

// 阻塞式弹出
$task = $redis->blPop('tasks', 10);
```

### 集合（Set）

```php
use Larmias\Redis\Redis;

$redis = $container->get(Redis::class);

// 添加元素到集合
$redis->sAdd('tags', 'php');
$redis->sAdd('tags', 'redis');
$redis->sAdd('tags', 'mysql');

// 获取集合所有元素
$tags = $redis->sMembers('tags');

// 检查元素是否在集合中
$exists = $redis->sIsMember('tags', 'php');

// 获取集合元素数量
$count = $redis->sCard('tags');

// 移除元素
$redis->sRem('tags', 'mysql');

// 随机获取元素
$tag = $redis->sRandMember('tags');

// 随机获取多个元素
$tags = $redis->sRandMember('tags', 2);

// 集合交集
$redis->sAdd('set1', 'a', 'b', 'c');
$redis->sAdd('set2', 'b', 'c', 'd');
$intersection = $redis->sInter('set1', 'set2');

// 集合并集
$union = $redis->sUnion('set1', 'set2');

// 集合差集
$diff = $redis->sDiff('set1', 'set2');
```

### 有序集合（Sorted Set）

```php
use Larmias\Redis\Redis;

$redis = $container->get(Redis::class);

// 添加元素到有序集合
$redis->zAdd('leaderboard', 100, 'player1');
$redis->zAdd('leaderboard', 200, 'player2');
$redis->zAdd('leaderboard', 150, 'player3');

// 获取有序集合范围内的元素
$players = $redis->zRange('leaderboard', 0, -1);

// 获取有序集合范围内的元素（带分数）
$players = $redis->zRange('leaderboard', 0, -1, true);

// 获取指定分数范围内的元素
$players = $redis->zRangeByScore('leaderboard', 100, 200);

// 获取元素的排名
$rank = $redis->zRank('leaderboard', 'player2');

// 获取元素的分数
$score = $redis->zScore('leaderboard', 'player2');

// 获取有序集合元素数量
$count = $redis->zCard('leaderboard');

// 获取指定分数范围内的元素数量
$count = $redis->zCount('leaderboard', 100, 200);

// 增加元素的分数
$redis->zIncrBy('leaderboard', 50, 'player1');

// 移除元素
$redis->zRem('leaderboard', 'player3');
```

## 事务操作

### 基本事务

```php
use Larmias\Redis\Redis;

$redis = $container->get(Redis::class);

// 开启事务
$redis->multi();

// 执行多个命令
$redis->set('key1', 'value1');
$redis->set('key2', 'value2');
$redis->incr('counter');

// 执行事务
$result = $redis->exec();

// 取消事务
// $redis->discard();
```

### 监视键

```php
use Larmias\Redis\Redis;

$redis = $container->get(Redis::class);

// 监视键
$redis->watch('balance');

try {
    // 检查余额
    $balance = $redis->get('balance');
    
    // 开启事务
    $redis->multi();
    $redis->decrBy('balance', 100);
    
    // 执行事务
    $result = $redis->exec();
    
    if ($result === false) {
        echo "事务执行失败，键已被修改\n";
    }
} finally {
    // 取消监视
    $redis->unwatch();
}
```

## 发布订阅

### 发布消息

```php
use Larmias\Redis\Redis;

$redis = $container->get(Redis::class);

// 发布消息到频道
$redis->publish('channel:news', 'Hello, World!');

// 发布消息到多个频道
$channels = ['channel:news', 'channel:updates'];
$message = 'New update available';
foreach ($channels as $channel) {
    $redis->publish($channel, $message);
}
```

### 订阅频道

```php
use Larmias\Redis\Redis;

$redis = $container->get(Redis::class);

// 订阅频道
$redis->subscribe(['channel:news', 'channel:updates'], function ($redis, $channel, $message) {
    echo "Received message from {$channel}: {$message}\n";
});

// 模式订阅
$redis->psubscribe(['channel:*'], function ($redis, $pattern, $channel, $message) {
    echo "Received message from {$channel} (pattern: {$pattern}): {$message}\n";
});
```

## 事件系统

### 事件监听

Redis 组件提供了事件系统，可以监听 Redis 命令的执行：

```php
use Larmias\Redis\Events\CommandExecuted;

$eventDispatcher->listen(CommandExecuted::class, function (CommandExecuted $event) {
    $command = $event->getCommand();
    $arguments = $event->getArguments();
    $result = $event->getResult();
    $connection = $event->getConnection();
    
    echo "Redis command executed: {$command}\n";
    echo "Arguments: " . json_encode($arguments) . "\n";
});
```

## 高级用法

### 管道操作

```php
use Larmias\Redis\Redis;

$redis = $container->get(Redis::class);

// 开启管道
$pipe = $redis->pipeline();

// 批量执行命令
$pipe->set('key1', 'value1');
$pipe->set('key2', 'value2');
$pipe->get('key1');
$pipe->get('key2');

// 执行管道
$results = $pipe->exec();
```

### Lua 脚本

```php
use Larmias\Redis\Redis;

$redis = $container->get(Redis::class);

// 执行 Lua 脚本
$script = '
    local key = KEYS[1]
    local value = ARGV[1]
    redis.call("SET", key, value)
    return redis.call("GET", key)
';

$result = $redis->eval($script, ['mykey'], ['myvalue']);

// 执行 Lua 脚本（带 SHA）
$sha = $redis->script('load', $script);
$result = $redis->evalSha($sha, ['mykey'], ['myvalue']);
```

### 位图操作

```php
use Larmias\Redis\Redis;

$redis = $container->get(Redis::class);

// 设置位
$redis->setBit('bitmap', 0, 1);
$redis->setBit('bitmap', 1, 0);
$redis->setBit('bitmap', 2, 1);

// 获取位
$bit = $redis->getBit('bitmap', 0);

// 统计位数为 1 的数量
$count = $redis->bitCount('bitmap');

// 位运算
$redis->setBit('bitmap1', 0, 1);
$redis->setBit('bitmap1', 1, 1);
$redis->setBit('bitmap2', 0, 1);
$redis->setBit('bitmap2', 1, 0);

// 位与运算
$redis->bitOp('AND', 'result', 'bitmap1', 'bitmap2');
```

### 地理位置操作

```php
use Larmias\Redis\Redis;

$redis = $container->get(Redis::class);

// 添加地理位置
$redis->geoAdd('locations', 116.404, 39.915, 'Beijing');
$redis->geoAdd('locations', 121.474, 31.230, 'Shanghai');
$redis->geoAdd('locations', 113.264, 23.129, 'Guangzhou');

// 获取地理位置
$location = $redis->geoPos('locations', 'Beijing');

// 计算距离
$distance = $redis->geoDist('locations', 'Beijing', 'Shanghai', 'km');

// 获取指定范围内的位置
$locations = $redis->geoRadius('locations', 116.404, 39.915, 500, 'km');

// 获取指定成员范围内的位置
$locations = $redis->geoRadiusByMember('locations', 'Beijing', 500, 'km');
```