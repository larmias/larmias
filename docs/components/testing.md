# 测试

`larmias/testing` 让 PHPUnit 用例运行在 Larmias 引擎进程里（Swoole 或 Workerman），从而可以使用协程、定时器、上下文等常驻内存能力；同时提供启动本地 TCP/HTTP 子进程服务的 trait，便于编写需要真实网络连接的集成测试。

## 安装

```bash
composer require --dev larmias/testing
```

组件提供可执行脚本 `vendor/bin/larmias-phpunit`，依赖 `phpunit/phpunit ^9.6`，无需注册服务提供者。

## 运行测试

```bash
# 不启动引擎，等价于直接运行 phpunit
vendor/bin/larmias-phpunit --engine=none

# 在引擎进程中运行
vendor/bin/larmias-phpunit --engine=swoole
vendor/bin/larmias-phpunit --engine=workerman

# 只指定驱动类，引擎名由驱动反推
vendor/bin/larmias-phpunit --driver="Larmias\Engine\Swoole\Driver"

# 查看可用引擎
vendor/bin/larmias-phpunit --list-engines
```

| 参数 | 说明 |
| --- | --- |
| `--engine=swoole\|workerman\|none` | 选择测试引擎；`none` 表示不启动引擎。也可用环境变量 `LARMIAS_TEST_ENGINE` 指定 |
| `--driver=FQCN` | 直接指定引擎驱动类，优先于 `--engine` 提供的默认驱动 |
| `--prepend=file` | 在启动引擎前引入文件，用于引导应用容器 |
| `--list-engines` | 打印可用引擎名后退出 |

`--engine`、`--driver`、`--prepend` 同时支持 `--key=value` 与 `--key value` 两种写法；其余参数原样透传给 PHPUnit（如 `--filter`、`--testsuite`、`--stop-on-failure`）。

::: warning 引擎模式需要容器已初始化
`--engine=swoole|workerman` 会从容器读取内核，因此在引擎模式下必须先完成应用引导，例如：

```bash
vendor/bin/larmias-phpunit --engine=swoole --prepend=tests/bootstrap.php
```

未引导时会因容器未初始化而报错；`--engine=none` 无此要求。
:::

## 引擎模式要点

- **单进程**：不启动 Master/Worker 多进程结构，PHPUnit 直接在当前进程内执行，worker 名为 `TestingProcess`，用例不要依赖多 worker 行为；
- **配置来源**：应用 `getEngineConfig()`（或 `config/engine.php`）与入口参数合并，入口参数优先；两者都没给出 `driver` 时抛 `config not set driver.`；
- **引擎校验**：引擎名必须是 `swoole` / `workerman` / `none`，否则抛 `Unsupported test engine: xxx. Supported: swoole, workerman`；
- **引擎判定**：只给 `--driver` 时按驱动类反推引擎名，匹配不到内置驱动则 `Engine::name()` 为 `null`；
- **收尾**：全部用例跑完后停止 worker，脚本以 PHPUnit 的退出码退出。

Workerman 引擎下由组件完成单进程的事件循环初始化，用例不需要自己启动 `Worker::runAll()`，协程与定时器可直接使用。

## 按引擎编排用例

`Larmias\Testing\Engine` 提供运行期的引擎信息：

| 方法 | 说明 |
| --- | --- |
| `Engine::engines(): array` | 可用引擎名，当前为 `['swoole', 'workerman']` |
| `Engine::name(): ?string` | 当前引擎名；`--engine=none` 下为 `none`，无法判定时为 `null` |
| `Engine::getEngineConfig(): array` | 合并后的引擎配置 |
| `Engine::setConfig(array $config)` | 替换后续运行使用的配置 |

依赖引擎能力的用例应显式跳过，避免在 `--engine=none` 下失败：

```php
use Larmias\Testing\Engine;
use PHPUnit\Framework\TestCase;

class CoroutineTest extends TestCase
{
    protected function setUp(): void
    {
        if (Engine::name() === null || Engine::name() === 'none') {
            $this->markTestSkipped('该用例需要引擎环境，请用 --engine=swoole 运行。');
        }
    }
}
```

## 使用协程与定时器

引擎模式下协程、定时器、上下文等实现已绑定到容器，可直接通过门面或辅助函数使用：

```php
use Larmias\Coroutine\Coroutine;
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

`--engine=none` 下没有协程实现，这类用例需用 `--engine=swoole` / `--engine=workerman` 运行。

定时器同理，可用 `Timer::after()` / `Timer::tick()` / `Timer::sleep()`；忘记删除的定时器不会拖住整轮测试——全部用例结束后组件会统一 `clear()`。

## 启动本地测试服务

`LarmiasTest\Concerns\StartsLocalServer` trait 负责启动、等待与清理本地 TCP/HTTP 子进程服务，适合需要真实网络连接的集成测试：

```php
use LarmiasTest\Concerns\StartsLocalServer;
use PHPUnit\Framework\TestCase;

class HttpIntegrationTest extends TestCase
{
    use StartsLocalServer;

    protected static ?string $testServerScript = __DIR__ . '/http_server.php';

    public static function setUpBeforeClass(): void
    {
        if (static::disableTestServersInEngine()) {
            return;
        }
        static::startTestServer();
    }

    protected function setUp(): void
    {
        $this->skipIfTestServersDisabled();
    }

    public static function tearDownAfterClass(): void
    {
        static::stopAllTestServers();
        static::$testServersDisabled = false;
    }

    public function testHello(): void
    {
        $url = static::serverUrl('/hello'); // http://127.0.0.1:<port>/hello
        // 发起请求并断言
    }
}
```

服务脚本的约定：子进程以 `php <script> <port> [args...]` 启动，脚本从 `$argv[1]` 读取监听端口。

trait API（均为 `protected`）：

| 方法 | 说明 |
| --- | --- |
| `startTestServer(?string $script = null, ?int $port = null, array $args = []): int` | 启动服务并返回端口；`$script` 缺省取 `static::$testServerScript`，端口缺省随机取 20000-40000 |
| `stopTestServer(?int $port = null): void` | 停止指定端口的服务，缺省停止最后一个 |
| `stopAllTestServers(): void` | 停止本测试类启动的全部服务 |
| `waitForServerPort(int $port, int $timeoutMs = 5000): void` | 轮询等待端口可连接，超时抛异常并附带日志尾部 |
| `serverUrl(string $path = '', ?int $port = null): string` | 拼接 `http://127.0.0.1:<port>` 地址，无运行中服务时抛异常 |
| `serverPort(): int` | 当前服务端口，无运行中服务时抛异常 |
| `readServerLog(?int $port = null): string` | 读取日志末尾 2000 字符 |
| `testServerLogFile(int $port): string` | 日志文件路径：系统临时目录下 `larmias-test-server-<port>.log` |
| `disableTestServersInEngine(): bool` | 判断是否应禁用子进程服务，返回 `true` 时同时标记禁用 |
| `skipIfTestServersDisabled(): void` | 服务已被标记禁用时跳过当前测试 |

补充约定：

- 同一测试类内重复用同一端口 `startTestServer()` 会抛异常；启动后自动等待端口就绪，失败时停服并抛出带日志尾部的错误；
- 子进程使用 `LARMIAS_TEST_PHP` → `TEST_PHP_BINARY` → `PHP_BINARY` → `php` 中第一个可用值作为 PHP 可执行文件（swoole-cli 下 `PHP_BINARY` 不可直接调用时可用它指定）；
- 子进程输出写入日志文件（不接管道），停止服务时删除日志；
- 静态标记 `$testServersDisabled` 在同一个测试类内保持，跨类或复用同一进程时可在 `tearDownAfterClass()` 中复位。

### 引擎模式下的限制

Swoole 要求 `proc_open()` 在协程内调用，而 `setUpBeforeClass()` 这类类级钩子常在非协程上下文执行，会抛 `Swoole\Error`。因此：

- `disableTestServersInEngine()` 在 `proc_open()` 不可用或引擎不是 `none` 时返回 `true`；
- 用例中调用 `skipIfTestServersDisabled()` 将其跳过；
- 需要本地子进程服务的测试请用 `--engine=none` 运行。

::: tip 引入 trait
trait 的命名空间是 `LarmiasTest\Concerns`，文件位于包内 `src/Traits/StartsLocalServer.php`，与 PSR-4 目录规则不一致，无法自动加载。请在测试引导文件（如 `tests/bootstrap.php`）中显式引入：

```php
require_once __DIR__ . '/../vendor/larmias/testing/src/Traits/StartsLocalServer.php';
```
:::
