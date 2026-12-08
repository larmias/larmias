# 雪花 ID

雪花 ID 组件基于 `godruoyi/php-snowflake` 封装，提供分布式唯一 ID 生成能力，支持配置数据中心 ID、工作节点 ID、起始时间戳与序列号解析器。

## 安装与配置

```bash
composer require larmias/snowflake
```

组件通过 Composer 自动注册 `SnowflakeServiceProvider`，绑定 `IdGeneratorInterface` → `IdGenerator`。发布配置：

```bash
php bin/larmias vendor:publish
```

`config/snowflake.php`：

```php
<?php

use Larmias\Snowflake\Sequence\RedisSequenceResolver;

return [
    'datacenter_id' => 1,
    'worker_id' => 1,
    'start_timestamp' => 1603506264000,
    'sequence' => RedisSequenceResolver::class,
];
```

配置项：

| 键 | 默认值 | 说明 |
| --- | --- | --- |
| `datacenter_id` | `1` | 数据中心 ID |
| `worker_id` | `1` | 工作节点 ID，同一数据中心内需唯一 |
| `start_timestamp` | `1603506264000` | 起始时间戳（毫秒），决定 ID 的时间基准 |
| `sequence` | `RedisSequenceResolver::class` | 序列号解析器类名 |

::: warning
配置值可以是闭包，容器会通过 `invoke()` 调用以获取结果（适合运行时决定 worker id）。`datacenter_id` / `worker_id` / `start_timestamp` 最终都强转为 `int`。
:::

## 生成与解析 ID

```php
use Larmias\Snowflake\Contracts\IdGeneratorInterface;

/** @var IdGeneratorInterface $generator */
$generator = $container->get(IdGeneratorInterface::class);

$id = $generator->id();              // 返回 string

// 解析 ID 的各组成部分
$parts = $generator->parseId($id);           // 默认不转换
$parts = $generator->parseId($id, true);     // transform=true，时间戳等转为可读值
```

`parseId(string $id, bool $transform = false): array` 直接透传底层 `Snowflake::parseId()`，返回的数组包含时间戳、数据中心、工作节点、序列号等字段。测试示例：

```php
$generator->setDatacenterId(2);
$generator->setWorkerId(3);
$parts = $generator->parseId($generator->id(), true);
// $parts['workerid'] === 3, $parts['datacenter'] === 2
```

::: tip
`id()` 返回的是**字符串**。在 32 位 PHP 或数据库字段设计时注意用字符串/64 位整型存储，避免精度丢失。
:::

## 运行时调整

`IdGenerator` 提供 getter/setter，可在运行时修改参数（setter 会同步更新底层 `Snowflake` 实例）：

```php
$generator->getWorkerId();              // 当前 worker id
$generator->setWorkerId(3);             // 设置 worker id（返回 self）

$generator->getDatacenterId();
$generator->setDatacenterId(2);

$generator->getStartTimestamp();
$generator->setStartTimestamp(1603506264000);

$generator->getSequenceResolver();
$generator->setSequenceResolver($resolver);
```

## 序列号解析器

序列号决定同一毫秒内多个 ID 的区分方式。`SequenceResolverInterface` 继承 `Godruoyi\Snowflake\SequenceResolver`，只需实现 `sequence(int $currentTime): int`。

### RedisSequenceResolver（默认）

默认解析器用 Redis 保证分布式环境下同一毫秒的序列号递增：

```php
use Larmias\Snowflake\Sequence\RedisSequenceResolver;

$resolver = $container->get(RedisSequenceResolver::class);
$resolver->setPrefix('snowflake:');
$resolver->getPrefix();
```

实现细节：
- 通过 `RedisFactoryInterface::get()` 获取连接；
- 使用 Lua 脚本 `exists` + `psetex` 判断键是否存在（不存在则设为 0、TTL 1000ms 并返回 0），否则 `incrby 1`；
- 缓存键为 `prefix + 当前毫秒时间戳`。

::: warning
默认配置使用 Redis 解析器，需要集群能访问 Redis，且需安装并配置 `larmias/redis`（`RedisFactoryInterface` 由 redis 组件提供）。若单机或不想依赖 Redis，可实现自己的 `SequenceResolverInterface`（如基于计数器或 apcu）并在配置中替换 `sequence`。
:::

### 自定义解析器

```php
namespace App\Snowflake;

use Larmias\Snowflake\Contracts\SequenceResolverInterface;

class LocalSequenceResolver implements SequenceResolverInterface
{
    protected int $sequence = 0;

    public function sequence(int $currentTime): int
    {
        return $this->sequence++ % 4096;
    }
}
```

```php
// config/snowflake.php
'sequence' => App\Snowflake\LocalSequenceResolver::class,
```

或在运行时替换：

```php
$generator->setSequenceResolver(new LocalSequenceResolver());
```

## 相关接口

- `Larmias\Contracts\IdGeneratorInterface`：基础契约，仅 `id(): string`；
- `Larmias\Snowflake\Contracts\IdGeneratorInterface`：扩展契约，增加 `parseId()`、各参数 getter/setter 与序列号解析器访问；
- `Larmias\Snowflake\Contracts\SequenceResolverInterface`：序列号解析器契约。
