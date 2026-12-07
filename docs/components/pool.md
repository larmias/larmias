# 连接池组件

连接池组件提供了连接池管理功能，支持协程和非协程环境，包括连接创建、释放、心跳检测等。


## 安装与配置

### 安装

```bash
composer require larmias/pool
```

### 配置

在配置文件中设置连接池：

```php
// config/pool.php
return [
    'default' => [
        'min_active' => 1,
        'max_active' => 10,
        'wait_timeout' => 3.0,
        'max_idle_time' => 60.0,
        'max_lifetime' => 0.0,
        'heartbeat' => 0.0,
        'close_on_destruct' => false,
    ],
];
```

## 基本使用

### 创建连接池

```php
use Larmias\Pool\Pool;

class CustomPool extends Pool
{
    protected function createConnection(): ConnectionInterface
    {
        // 创建连接
        $connection = new CustomConnection();
        $connection->connect();
        return $connection;
    }
}

$pool = new CustomPool($container, [
    'min_active' => 1,
    'max_active' => 10,
]);
```

### 获取连接

```php
use Larmias\Pool\Pool;

$pool = new CustomPool($container);

// 获取连接
$connection = $pool->get();

try {
    // 使用连接
    $result = $connection->query('SELECT * FROM users');
} finally {
    // 释放连接
    $pool->release($connection);
}
```

### 释放连接

```php
use Larmias\Pool\Pool;

$pool = new CustomPool($container);

$connection = $pool->get();

try {
    // 使用连接
} finally {
    // 释放连接
    $pool->release($connection);
}
```

## 连接池配置

### 最小活跃连接数

```php
// 设置最小活跃连接数
$pool = new CustomPool($container, [
    'min_active' => 5,
]);
```

### 最大活跃连接数

```php
// 设置最大活跃连接数
$pool = new CustomPool($container, [
    'max_active' => 20,
]);
```

### 等待超时时间

```php
// 设置等待超时时间（秒）
$pool = new CustomPool($container, [
    'wait_timeout' => 5.0,
]);
```

### 最大空闲时间

```php
// 设置最大空闲时间（秒）
$pool = new CustomPool($container, [
    'max_idle_time' => 120.0,
]);
```

### 最大生命周期

```php
// 设置最大生命周期（秒）
$pool = new CustomPool($container, [
    'max_lifetime' => 3600.0,
]);
```

### 心跳检测

```php
// 启用心跳检测（秒）
$pool = new CustomPool($container, [
    'heartbeat' => 30.0,
]);

// 禁用心跳检测
$pool = new CustomPool($container, [
    'heartbeat' => 0.0,
]);
```

## 连接管理

### 获取连接信息

```php
use Larmias\Pool\Pool;

$pool = new CustomPool($container);

// 获取创建的连接数
$connectionCount = $pool->getConnectionCount();

// 获取空闲连接数
$idleCount = $pool->getIdleCount();

// 获取连接池配置
$options = $pool->getOptions();
```

### 关闭连接池

```php
use Larmias\Pool\Pool;

$pool = new CustomPool($container);

// 关闭连接池
$pool->close();
```

## 自定义连接

### 创建连接类

```php
namespace App\Pool;

use Larmias\Contracts\Pool\ConnectionInterface;

class CustomConnection implements ConnectionInterface
{
    protected mixed $connection;
    protected Pool $pool;
    protected int $connectTime;
    protected int $lastActiveTime;
    
    public function connect(): void
    {
        // 建立连接
        $this->connection = $this->createConnection();
    }
    
    public function close(): void
    {
        // 关闭连接
        if ($this->connection) {
            $this->connection->close();
            $this->connection = null;
        }
    }
    
    public function isConnected(): bool
    {
        // 检查连接是否有效
        return $this->connection && $this->connection->isConnected();
    }
    
    public function ping(): bool
    {
        // 心跳检测
        try {
            $this->connection->ping();
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }
    
    public function reset(): void
    {
        // 重置连接状态
        $this->connection->reset();
    }
    
    public function getPool(): Pool
    {
        return $this->pool;
    }
    
    public function setPool(Pool $pool): void
    {
        $this->pool = $pool;
    }
    
    public function getConnectTime(): int
    {
        return $this->connectTime;
    }
    
    public function setConnectTime(int $connectTime): void
    {
        $this->connectTime = $connectTime;
    }
    
    public function getLastActiveTime(): int
    {
        return $this->lastActiveTime;
    }
    
    public function setLastActiveTime(int $lastActiveTime): void
    {
        $this->lastActiveTime = $lastActiveTime;
    }
    
    protected function createConnection(): mixed
    {
        // 创建实际连接
        return new \PDO('mysql:host=localhost;dbname=test', 'root', 'password');
    }
}
```

### 创建连接池类

```php
namespace App\Pool;

use Larmias\Pool\Pool;
use Larmias\Contracts\Pool\ConnectionInterface;

class CustomPool extends Pool
{
    protected function createConnection(): ConnectionInterface
    {
        $connection = new CustomConnection();
        $connection->connect();
        return $connection;
    }
}
```

## 高级用法

### 数据库连接池

```php
namespace App\Pool;

use Larmias\Pool\Pool;
use Larmias\Contracts\Pool\ConnectionInterface;

class DatabasePool extends Pool
{
    protected function createConnection(): ConnectionInterface
    {
        $connection = new DatabaseConnection([
            'host' => 'localhost',
            'port' => 3306,
            'database' => 'test',
            'username' => 'root',
            'password' => 'password',
        ]);
        $connection->connect();
        return $connection;
    }
}

// 使用数据库连接池
$pool = new DatabasePool($container, [
    'min_active' => 2,
    'max_active' => 10,
    'heartbeat' => 30.0,
]);

$connection = $pool->get();

try {
    $result = $connection->query('SELECT * FROM users');
} finally {
    $pool->release($connection);
}
```

### Redis 连接池

```php
namespace App\Pool;

use Larmias\Pool\Pool;
use Larmias\Contracts\Pool\ConnectionInterface;

class RedisPool extends Pool
{
    protected function createConnection(): ConnectionInterface
    {
        $connection = new RedisConnection([
            'host' => '127.0.0.1',
            'port' => 6379,
        ]);
        $connection->connect();
        return $connection;
    }
}

// 使用 Redis 连接池
$pool = new RedisPool($container, [
    'min_active' => 1,
    'max_active' => 5,
]);

$connection = $pool->get();

try {
    $value = $connection->get('key');
} finally {
    $pool->release($connection);
}
```

### HTTP 客户端连接池

```php
namespace App\Pool;

use Larmias\Pool\Pool;
use Larmias\Contracts\Pool\ConnectionInterface;

class HttpClientPool extends Pool
{
    protected function createConnection(): ConnectionInterface
    {
        $connection = new HttpClientConnection([
            'base_uri' => 'https://api.example.com',
            'timeout' => 5.0,
        ]);
        $connection->connect();
        return $connection;
    }
}

// 使用 HTTP 客户端连接池
$pool = new HttpClientPool($container, [
    'min_active' => 1,
    'max_active' => 10,
    'max_idle_time' => 30.0,
]);

$connection = $pool->get();

try {
    $response = $connection->get('/users');
} finally {
    $pool->release($connection);
}
```

## 连接池管理

### 协程环境

```php
use Larmias\Pool\Pool;

// 在协程环境中使用连接池
go(function () use ($container) {
    $pool = new CustomPool($container, [
        'min_active' => 2,
        'max_active' => 10,
    ]);
    
    $connection = $pool->get();
    
    try {
        // 使用连接
    } finally {
        $pool->release($connection);
    }
});
```

### 非协程环境

```php
use Larmias\Pool\Pool;

// 在非协程环境中使用连接池
$pool = new CustomPool($container, [
    'min_active' => 1,
    'max_active' => 1,
]);

$connection = $pool->get();

try {
    // 使用连接
} finally {
    $pool->release($connection);
}
```