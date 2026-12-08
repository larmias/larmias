# 限流（Throttle）

限流组件提供基于 PSR-16 缓存的请求频率控制，内置四种算法，可作为 HTTP 中间件使用，也可在任意业务代码中直接调用。

## 安装与配置

```bash
composer require larmias/throttle
```

组件通过 Composer 自动注册 `ThrottleServiceProvider`，绑定 `ThrottleInterface` → `Throttle`。发布配置：

```bash
php bin/larmias vendor:publish
```

`config/throttle.php`：

```php
<?php

use Larmias\Throttle\Driver\CounterSlider;

return [
    // 限流算法驱动
    'driver' => CounterSlider::class,
    // 缓存键前缀
    'prefix' => 'throttle:',
];
```

配置项说明：

| 键 | 默认值 | 说明 |
| --- | --- | --- |
| `driver` | `Larmias\Throttle\Driver\CounterSlider::class` | 限流算法驱动类名，容器通过 `make()` 实例化 |
| `prefix` | `throttle:` | 缓存键前缀，最终键为 `prefix + 业务 key` |

::: tip
算法驱动依赖 `Psr\SimpleCache\CacheInterface` 与 `ContextInterface`，由容器注入。前者由缓存组件的 `CacheServiceProvider` 绑定（取默认缓存驱动），因此使用前需确保缓存组件可用。
:::

## 调用链路

限流请求从 HTTP 进入到响应返回，完整链路如下：

```
请求进入
  ↓
ThrottleMiddleware::process()
  ├─ getKey($request)      → md5(URI path) 作为业务 key
  ├─ getRateLimit()        → [maxRequests=100, duration=60]
  ↓
ThrottleInterface::allow(key, [maxRequests, duration])
  ├─ 空 key 或空 rateLimit → 直接放行（返回 true）
  ├─ getKey()              → 加前缀 "throttle:" + md5(path)
  ├─ microtime(true)       → 当前时间戳
  ↓
ThrottleDriverInterface::allow(key, microTime, maxRequests, duration)
  ├─ 读写 PSR-16 缓存（计数 / 时间戳 / 令牌数）
  ├─ setCurRequests()      → 记录当前请求数到上下文
  └─ setWaitSeconds()      → 记录需等待秒数到上下文
  ↓
Throttle::allow() 把结果写入上下文（Throttle::allow 信息）
  ├─ allow = false         → 抛 RateLimitOfErrorException（默认 429），携带 wait_seconds
  └─ allow = true          → 继续 $handler->handle($request)
  ↓
addRateLimitHeaderToResponse() 仅对 2xx 响应写入三个响应头
  ├─ X-Rate-Limit-Limit     → max_requests
  ├─ X-Rate-Limit-Remaining → max(remaining, 0)
  └─ X-Rate-Limit-Reset     → now_time + expire
```

上下文中的限流信息可通过 `ThrottleInterface::getAllowInfo()` 获取，字段包括：

| 字段 | 说明 |
| --- | --- |
| `now_time` | 当前时间戳（取整） |
| `expire` | 窗口时长（秒） |
| `max_requests` | 窗口内最大请求数 |
| `remaining` | 剩余可用次数 |
| `wait_seconds` | 需等待的秒数 |

## 基本使用

### 直接调用

```php
use Larmias\Contracts\ThrottleInterface;

/** @var ThrottleInterface $throttle */
$throttle = $container->get(ThrottleInterface::class);

// rateLimit = [最大请求数, 时间窗口秒数]
if ($throttle->allow('user:'. $userId, [10, 60])) {
    // 允许：60 秒内最多 10 次
} else {
    // 被限流
}

$info = $throttle->getAllowInfo();
```

`allow()` 约定：

- `$key` 为空或 `$rateLimit` 为空数组时，**直接放行**（不做任何限流），`getAllowInfo()` 返回空数组；
- 限流规则采用 `[maxRequests, duration]`。两项均须为正整数。非空规则缺项或含有零、负数、数字字符串时抛出 `InvalidArgumentException`，异常包含限流键和字段名；
- 命中限流返回 `false`，否则返回 `true`。

### HTTP 中间件

```php
use Larmias\Throttle\Middleware\ThrottleMiddleware;

// 在路由或全局中间件中使用
$router->get('/api/resource', '...')->middleware(ThrottleMiddleware::class);
```

默认行为（`ThrottleMiddleware`）：

| 方法 | 默认实现 | 说明 |
| --- | --- | --- |
| `getKey($request)` | `md5($request->getUri()->getPath())` | 按请求路径限流 |
| `getRateLimit()` | `[100, 60]` | 60 秒最多 100 次 |
| `showRateLimit` | `true` | 是否输出限流响应头 |
| `rateLimited()` | 抛 `RateLimitOfErrorException` | 默认消息 `Too Many Requests`、状态码 429 |

### 自定义中间件

继承 `ThrottleMiddleware` 覆写钩子，按用户/IP 限流并调整规则：

```php
namespace App\Middleware;

use Larmias\Throttle\Middleware\ThrottleMiddleware;
use Psr\Http\Message\ServerRequestInterface;

class ApiThrottleMiddleware extends ThrottleMiddleware
{
    protected function getKey(ServerRequestInterface $request): string
    {
        // 按客户端 IP + 路径限流
        return $request->getServerParams()['remote_addr'] ?? 'unknown';
    }

    protected function getRateLimit(): array
    {
        return [10, 60]; // 每分钟 10 次
    }
}
```

## 限流算法

通过 `config/throttle.php` 的 `driver` 切换，四种驱动均实现 `ThrottleDriverInterface`：

| 驱动 | 算法 | 特点 |
| --- | --- | --- |
| `CounterFixed` | 固定窗口计数 | 实现简单；窗口边界处可能出现瞬时流量翻倍 |
| `CounterSlider` | 滑动窗口计数 | 默认驱动，平滑窗口边界；缓存中保存每次请求的时间戳数组 |
| `TokenBucket` | 令牌桶 | 允许短时突发；按 `maxRequests/duration` 速率生成令牌 |
| `LeakyBucket` | 漏桶 | 恒定速率放行，超出排队/拒绝；每次请求至少间隔 `duration/maxRequests` 秒 |

各算法对 `rateLimit = [maxRequests, duration]` 的解释略有差异：

- `CounterFixed` / `CounterSlider`：窗口内最多 `maxRequests` 次请求；
- `TokenBucket`：桶容量 `maxRequests`，以 `maxRequests/duration` 个/秒补充令牌；
- `LeakyBucket`：每 `duration/maxRequests` 秒放行一个请求。

### 自定义算法

实现 `ThrottleDriverInterface`，并在配置中指定类名：

```php
use Larmias\Throttle\Contracts\ThrottleDriverInterface;

class MyDriver implements ThrottleDriverInterface
{
    public function __construct(
        \Psr\SimpleCache\CacheInterface $cache,
        \Larmias\Contracts\ContextInterface $context
    ) {}

    public function allow(string $key, float $microTime, int $maxRequests, int $duration): bool { /* ... */ }
    public function getCurRequests(): int { /* ... */ }
    public function getWaitSeconds(): int { /* ... */ }
}
```

```php
// config/throttle.php
'driver' => MyDriver::class,
```

容量与等待秒数通过 `getCurRequests()` / `getWaitSeconds()` 反馈给上层：剩余次数 = `maxRequests - getCurRequests()`，等待秒数进入限流异常与响应头计算。

## 异常与响应

限流命中时，`ThrottleMiddleware::rateLimited()` 抛出 `RateLimitOfErrorException`：

| 方法 | 默认 | 说明 |
| --- | --- | --- |
| `getStatusCode()` | `429` | HTTP 状态码 |
| `getMessage()` | `Too Many Requests` | 异常消息 |
| `getWaitSeconds()` / `setWaitSeconds()` | `0` | 建议等待秒数，由中间件从限流信息中写入 |

## 响应头

`ThrottleMiddleware` 仅对状态码为 2xx 的响应写入限流头（非 2xx 不写）：

| 响应头 | 取值 |
| --- | --- |
| `X-Rate-Limit-Limit` | 最大请求数 |
| `X-Rate-Limit-Remaining` | 剩余次数，最小为 0 |
| `X-Rate-Limit-Reset` | 当前时间戳 + 窗口秒数 |

如果不需要这些响应头，继承中间件并把 `protected bool $showRateLimit = false;` 设为 `false`。
