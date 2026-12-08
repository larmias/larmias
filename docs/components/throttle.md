# 限流（Throttle）

限流组件提供基于 PSR-16 缓存的请求频率控制，内置四种算法，可作为 HTTP 中间件使用，也可在业务代码中直接调用。

## 安装与配置

```bash
composer require larmias/throttle
```

`ThrottleServiceProvider` 用 `bindIf` 绑定 `ThrottleInterface` → `Throttle`，并注册配置发布。发布后的 `config/throttle.php`：

```php
use Larmias\Throttle\Driver\CounterSlider;

return [
    'driver' => CounterSlider::class,
    'prefix' => 'throttle:',
];
```

| 键 | 默认值 | 说明 |
| --- | --- | --- |
| `driver` | `CounterSlider::class` | 限流算法驱动类，由容器 `make()` 实例化 |
| `prefix` | `throttle:` | 缓存键前缀，最终键为 `prefix + 业务 key` |

驱动依赖 `Psr\SimpleCache\CacheInterface` 与 `ContextInterface`（由容器注入），需确保缓存组件已绑定默认缓存驱动。

## 基本使用

从容器取 `ThrottleInterface`：

```php
use Larmias\Contracts\ThrottleInterface;

/** @var ThrottleInterface $throttle */
$throttle = $container->get(ThrottleInterface::class);

// rateLimit = [最大请求数, 时间窗口秒数]
if ($throttle->allow('user:' . $userId, [10, 60])) {
    // 允许：60 秒内最多 10 次
} else {
    // 被限流
}

$info = $throttle->getAllowInfo();
```

`allow(string $key, array $rateLimit = []): bool` 的行为：

- `$key` 为空字符串或 `$rateLimit` 为空数组时**直接放行**（不做限流），`getAllowInfo()` 返回空数组；
- 规则为 `[maxRequests, duration]`，两项必须是**正整数**；缺项或含零、负数、数字字符串（如 `['1', 60]`）时抛 `InvalidArgumentException`，消息含限流键与字段名；
- 命中限流返回 `false`，否则 `true`。

`getAllowInfo()` 返回当前请求的最近一次限流信息：

| 字段 | 说明 |
| --- | --- |
| `now_time` | 当前时间戳（取整） |
| `expire` | 窗口时长（秒） |
| `max_requests` | 窗口内最大请求数 |
| `remaining` | 剩余可用次数 |
| `wait_seconds` | 建议等待秒数 |

## HTTP 中间件

```php
use Larmias\Throttle\Middleware\ThrottleMiddleware;

$router->get('/api/resource', '...')->middleware(ThrottleMiddleware::class);
```

默认行为：

| 钩子 | 默认实现 | 说明 |
| --- | --- | --- |
| `getKey($request)` | `md5($request->getUri()->getPath())` | 按请求路径限流 |
| `getRateLimit()` | `[100, 60]` | 60 秒最多 100 次 |
| `showRateLimit` | `true` | 是否输出限流响应头 |
| `rateLimited()` | 抛 `RateLimitOfErrorException` | 默认消息 `Too Many Requests`、状态码 429 |

自定义中间件时继承 `ThrottleMiddleware` 覆写钩子：

```php
namespace App\Middleware;

use Larmias\Throttle\Middleware\ThrottleMiddleware;
use Psr\Http\Message\ServerRequestInterface;

class ApiThrottleMiddleware extends ThrottleMiddleware
{
    protected function getKey(ServerRequestInterface $request): string
    {
        return $request->getServerParams()['remote_addr'] ?? 'unknown';  // 按 IP 限流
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
| `CounterFixed` | 固定窗口计数 | 简单；窗口边界可能出现瞬时流量翻倍 |
| `CounterSlider` | 滑动窗口计数 | 默认驱动，平滑边界；缓存保存窗口内请求时间戳数组 |
| `TokenBucket` | 令牌桶 | 允许短时突发；按 `maxRequests/duration` 个/秒补充令牌，桶容量 `maxRequests` |
| `LeakyBucket` | 漏桶 | 恒定速率放行，每 `duration/maxRequests` 秒放行一次 |

`rateLimit = [maxRequests, duration]` 对不同驱动的含义：

- `CounterFixed` / `CounterSlider`：窗口内最多 `maxRequests` 次；
- `TokenBucket`：桶容量 `maxRequests`，速率 `maxRequests/duration` 个/秒；
- `LeakyBucket`：放行间隔 `duration/maxRequests` 秒，每次只放行一个。

::: warning `remaining` 字段的含义
`remaining = maxRequests - getCurRequests()`，但 `getCurRequests()` 在不同驱动下含义不同：计数类驱动是窗口内已请求数，Token / 漏桶驱动是本次消费后的桶内余量映射。它反映驱动的内部状态，并非所有算法下都等于"本窗口还能请求几次"。
:::

### 自定义算法

实现 `ThrottleDriverInterface`（可继承 `Driver` 基类，它已提供 `getCurRequests()` / `setCurRequests()` / `getWaitSeconds()` / `setWaitSeconds()` 的上下文存取），并在配置中指定类名：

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

## 异常与响应头

限流命中时 `ThrottleMiddleware::rateLimited()` 抛 `RateLimitOfErrorException`（继承 `RuntimeException`）：

| 方法 | 默认 | 说明 |
| --- | --- | --- |
| `getStatusCode()` | `429` | HTTP 状态码 |
| `getMessage()` | `Too Many Requests` | 异常消息 |
| `getWaitSeconds()` / `setWaitSeconds()` | `0` | 建议等待秒数，由中间件从限流信息写入 |

中间件**仅对 2xx 响应**写入限流头（非 2xx 或限流信息为空时不写）：

| 响应头 | 取值 |
| --- | --- |
| `X-Rate-Limit-Limit` | 最大请求数 |
| `X-Rate-Limit-Remaining` | 剩余次数，最小为 0 |
| `X-Rate-Limit-Reset` | 当前时间戳 + 窗口秒数 |

不需要响应头时继承中间件并设 `protected bool $showRateLimit = false;`。
