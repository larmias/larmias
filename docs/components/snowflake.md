# 雪花 ID

雪花 ID 组件基于 `godruoyi/php-snowflake` 封装，提供分布式唯一 ID 生成能力，支持配置数据中心 ID、工作节点 ID、起始时间戳与序列号解析器。

## 安装与服务注册

```bash
composer require larmias/snowflake
```

`SnowflakeServiceProvider` 由 Composer 自动注册，用 `bindIf` 绑定扩展契约 `Larmias\Snowflake\Contracts\IdGeneratorInterface` → `IdGenerator`（可提前绑定覆盖）。基础契约 `Larmias\Contracts\IdGeneratorInterface` 仅声明 `id(): string`，组件不绑定它。

发布配置：

```bash
php bin/larmias vendor:publish -p Larmias\Snowflake\Providers\SnowflakeServiceProvider
```

## 配置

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

| 键 | 默认值 | 说明 |
| --- | --- | --- |
| `datacenter_id` | `1` | 数据中心 ID |
| `worker_id` | `1` | 工作节点 ID，同一数据中心内需唯一 |
| `start_timestamp` | `1603506264000` | 起始时间戳（毫秒），决定 ID 的时间基准 |
| `sequence` | `RedisSequenceResolver::class` | 序列号解析器类名 |

::: warning
配置值可以是闭包，容器会调用它取结果（适合运行时决定 worker id）。`datacenter_id` / `worker_id` / `start_timestamp` 最终都强转为 `int`。
:::

## 生成与解析 ID

```php
use Larmias\Snowflake\Contracts\IdGeneratorInterface;

/** @var IdGeneratorInterface $generator */
$generator = $container->get(IdGeneratorInterface::class);

$id = $generator->id();              // 返回 string

$parts = $generator->parseId($id);       // 各字段为二进制字符串
$parts = $generator->parseId($id, true); // 各字段转为整数
```

`parseId(string $id, bool $transform = false): array` 返回的键为 `timestamp` / `sequence` / `workerid` / `datacenter`：

| 字段 | `transform=false` | `transform=true` |
| --- | --- | --- |
| `timestamp` | 二进制字符串 | 距起始时间戳的毫秒偏移 |
| `sequence` | 二进制字符串 | 序列号数值 |
| `workerid` | 二进制字符串 | 工作节点 ID |
| `datacenter` | 二进制字符串 | 数据中心 ID |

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

`IdGenerator` 提供 getter/setter，setter 返回 `self` 可链式调用：

```php
$generator->getWorkerId();              // 当前 worker id
$generator->setWorkerId(3);

$generator->getDatacenterId();
$generator->setDatacenterId(2);

$generator->getStartTimestamp();
$generator->setStartTimestamp(1603506264000);

$generator->getSequenceResolver();
$generator->setSequenceResolver($resolver);
```

::: warning
setter 只修改数值，不校验范围。需自行保证各节点的 `datacenter_id` / `worker_id` 唯一且不超过底层位数上限，否则可能产生重复 ID。
:::

## 序列号解析器

序列号用于区分同一毫秒内生成的多个 ID。`SequenceResolverInterface` 继承 `Godruoyi\Snowflake\SequenceResolver`，自定义时只需实现 `sequence(int $currentTime): int`。

### RedisSequenceResolver（默认）

默认解析器借助 Redis 保证分布式环境下序列号递增。构造时通过 `RedisFactoryInterface::get()` 获取连接，故需安装并配置 `larmias/redis`，且集群能访问 Redis。

```php
use Larmias\Snowflake\Sequence\RedisSequenceResolver;

/** @var RedisSequenceResolver $resolver */
$resolver = $container->get(RedisSequenceResolver::class);
$resolver->setPrefix('snowflake:');
$resolver->getPrefix();
```

缓存键为 `prefix + 当前毫秒时间戳`，`prefix` 默认为空字符串。TTL 固定为 1000ms，无需配置。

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

在配置中替换：

```php
'sequence' => App\Snowflake\LocalSequenceResolver::class,
```

或运行时替换：

```php
$generator->setSequenceResolver(new LocalSequenceResolver());
```

## 接口速查

| 接口 | 方法 |
| --- | --- |
| `Larmias\Contracts\IdGeneratorInterface` | `id(): string` |
| `Larmias\Snowflake\Contracts\IdGeneratorInterface` | `parseId()`、`getSequenceResolver()` / `setSequenceResolver()`、`getStartTimestamp()` / `setStartTimestamp()`、`getWorkerId()` / `setWorkerId()`、`getDatacenterId()` / `setDatacenterId()` |
| `Larmias\Snowflake\Contracts\SequenceResolverInterface` | 继承 `Godruoyi\Snowflake\SequenceResolver` |
