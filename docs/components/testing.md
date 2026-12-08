# 测试

测试组件让 PHPUnit 用例可以运行在 Larmias 的运行容器中（Swoole 或 Workerman 引擎），从而支持协程、定时器、上下文等常驻内存能力；同时提供启动本地 TCP/HTTP 测试服务的辅助 trait。

## 安装

```bash
composer require --dev larmias/testing
```

组件提供可执行脚本 `vendor/bin/larmias-phpunit`，依赖 `phpunit/phpunit ^9.6`。

## 运行测试

```bash
# 不启动引擎，直接运行 PHPUnit（等价于原生 phpunit）
vendor/bin/larmias-phpunit --engine=none

# 在 Swoole 引擎中运行
vendor/bin/larmias-phpunit --engine=swoole

# 在 Workerman 引擎中运行
vendor/bin/larmias-phpunit --engine=workerman

# 直接指定驱动类
vendor/bin/larmias-phpunit --driver="Larmias\Engine\Swoole\Driver"

# 查看支持的引擎
vendor/bin/larmias-phpunit --list-engines
```

脚本参数：

| 参数 | 说明 |
| --- | --- |
| `--engine=swoole\|workerman\|none` | 选择测试引擎；`none` 表示不启动引擎直接跑 PHPUnit |
| `--driver=FQCN` | 直接指定引擎驱动类 |
| `--prepend=file` | 前置引入的文件 |
| `--list-engines` | 列出支持的引擎 |

也可用环境变量 `LARMIAS_TEST_ENGINE` 指定引擎；swoole-cli 场景下可用 `LARMIAS_TEST_PHP` / `TEST_PHP_BINARY` 指定启动子进程用的 PHP 可执行文件。其余参数原样透传给 PHPUnit。

## 引擎模式

`Larmias\Testing\Engine::run()` 的工作流程：

1. 解析 `engine` / `driver`，未指定 driver 时按引擎名取内置映射：
   - `swoole` → `Larmias\Engine\Swoole\Driver`
   - `workerman` → `Larmias\Engine\WorkerMan\Driver`
2. 合并引擎配置（优先取应用的 `getEngineConfig()` 或 `config/engine.php`，再覆盖入口传入的配置）；
3. 强制使用 `MODE_BASE`，构造一个名为 `TestingProcess` 的 `WORKER_PROCESS`；
4. 在该 worker 的 `ON_WORKER_START` 中实例化 PHPUnit `Application` 并执行用例；
5. Workerman 引擎下额外调用 `WorkerManWorker::initWorker()` 初始化全局事件循环（单进程无 `Worker::runAll()`）；
6. 用例结束后清理定时器、停止 worker，返回 PHPUnit 退出码。

要点：

- 测试统一使用**单进程**：不启动 Master/Worker 多进程结构，PHPUnit 在当前进程执行；
- 引擎名未显式指定时，会根据 driver 自动推断；
- `Engine` 提供静态方法 `engines(): array`（可用引擎名）、`name(): ?string`（当前引擎）、`getEngineConfig(): array`、`setConfig(array)`。

## 在用例中使用引擎能力

引擎模式下，容器已绑定协程、定时器、上下文等实现，可直接通过门面/辅助函数使用：

```php
use Larmias\Coroutine\Coroutine;
use Larmias\Engine\Timer;
use PHPUnit\Framework\TestCase;

class MyTest extends TestCase
{
    public function testCoroutine(): void
    {
        $value = null;
        $co = Coroutine::create(function () use (&$value) {
            $value = 'done';
        });
        $this->assertSame('done', $value);
        $this->assertGreaterThan(0, $co->getId());
    }
}
```

::: warning
协程相关用例需要引擎环境，请通过 `--engine=swoole` / `--engine=workerman` 运行；`--engine=none` 下没有协程实现。
:::

## 启动本地测试服务

`LarmiasTest\Concerns\StartsLocalServer` trait 提供启动、等待、清理本地 TCP/HTTP 子进程服务的能力，适合需要真实网络连接的集成测试。

```php
use LarmiasTest\Concerns\StartsLocalServer;
use PHPUnit\Framework\TestCase;

class HttpIntegrationTest extends TestCase
{
    use StartsLocalServer;

    protected static ?string $testServerScript = __DIR__ . '/http_server.php';

    public static function setUpBeforeClass(): void
    {
        static::startTestServer();
    }

    public static function tearDownAfterClass(): void
    {
        static::stopAllTestServers();
    }

    public function testRequest(): void
    {
        $url = static::serverUrl('/hello'); // http://127.0.0.1:<port>/hello
        // 发起请求并断言
    }
}
```

trait API：

| 方法 | 说明 |
| --- | --- |
| `startTestServer(?string $script, ?int $port, array $args): int` | 启动服务，返回监听端口；未指定端口时随机取 20000-40000 |
| `stopTestServer(?int $port): void` | 停止指定端口服务，缺省停止最后一个 |
| `stopAllTestServers(): void` | 停止所有本测试类启动的服务 |
| `waitForServerPort(int $port, int $timeoutMs = 5000): void` | 等待端口可连接，超时抛异常并附带服务日志尾部 |
| `serverUrl(string $path = '', ?int $port = null): string` | 拼接服务 URL |
| `serverPort(): int` | 当前服务端口 |
| `readServerLog(?int $port = null): string` | 读取服务日志（最后 2000 字符） |
| `disableTestServersInEngine(): bool` | 引擎模式下禁用子进程服务（见下） |
| `skipIfTestServersDisabled(): void` | 若服务被禁用则跳过当前测试 |

### 引擎模式下的限制

Swoole 要求 `proc_open()` 在协程内调用，而 PHPUnit 的类级钩子可能在非协程上下文执行，会抛 `Swoole\Error`。因此：

- `disableTestServersInEngine()` 在检测到引擎非 `none` 或 `proc_open` 不可用时，标记服务为禁用；
- 集成测试应调用 `skipIfTestServersDisabled()` 跳过；
- 需要本地子进程服务的测试请用 `--engine=none` 运行。

服务日志写入系统临时目录 `larmias-test-server-<port>.log`，测试结束会清理；输出重定向到文件而非管道，避免管道无人读取导致子进程阻塞。
