# 测试指南

Larmias 使用 PHPUnit 10，测试入口是 `tests/phpunit`（对 `src/testing/bin/larmias-phpunit` 的薄封装）。本文说明测试的分层、运行方式与编写约定。

## 1. 分层模型

测试按 `#[Group(...)]` 属性分为三层，配置见 `phpunit.xml.dist`：

| 分组 | 含义 | 运行环境 | 默认是否执行 |
| --- | --- | --- | --- |
| `unit` | 纯逻辑，无外部进程与服务 | `--engine=none` | 是 |
| `engine` | 依赖事件循环 / 协程 / 引擎进程 | `--engine=swoole` 或 `workerman` | 是（需对应扩展） |
| `integration` | 依赖 Redis / MySQL / 本地子进程服务 | 按需，需外部服务就绪 | 否 |

`phpunit.xml.dist` 只定义一个测试套件，整包扫描 `tests/` 下所有 `*Test.php`，**新增测试文件无需修改配置**。默认在 XML 中排除 `integration`；命令行 `--group` 会覆盖该排除规则，可单独或组合运行。

## 2. 运行方式

### 2.1 按层运行（推荐）

```bash
composer test              # unit（默认，等价于 test:unit）
composer test:unit         # unit，--engine=none
composer test:engine       # engine，--engine=swoole
composer test:integration  # integration，--engine=none，需外部服务
composer test:all          # 三层全跑，--engine=swoole
```

### 2.2 直接用入口脚本

```bash
php tests/phpunit --engine=none                       # 默认：unit + engine 之外的全部（即 unit）
php tests/phpunit --engine=none --group unit          # 只跑 unit
php tests/phpunit --engine=swoole --group engine      # 在 Swoole 引擎进程内跑 engine
php tests/phpunit --engine=workerman --group engine   # 在 Workerman 引擎进程内跑 engine
php tests/phpunit --engine=none --group integration   # 跑 integration（覆盖默认排除）
php tests/phpunit --engine=none --group unit,engine   # 组合多个分组
php tests/phpunit --list-engines                      # 列出支持的引擎
```

入口私有参数在转交给 PHPUnit 前被解析，其余参数（如 `--filter`、`--testdox`、文件路径）原样透传：

- `--engine=swoole|workerman|none`：选择运行引擎；`none` 表示不启动引擎，直接跑 PHPUnit。
- `--driver=<FQCN>`：自定义引擎驱动类。
- `--prepend=<file>`：在引导前加载指定 PHP 文件。
- `--list-engines`：打印支持的引擎列表后退出。

### 2.3 单文件 / 单用例

```bash
php tests/phpunit --engine=none tests/Collection/ArrTest.php
php tests/phpunit --engine=none --filter 'LarmiasTest\\Collection\\ArrTest::testAccessible'
```

### 2.4 引擎模式说明

`--engine=swoole|workerman` 会把 PHPUnit 放进一个单进程（`MODE_BASE`）引擎 worker 中执行，用于测试协程、定时器、Client、Server 回调等依赖事件循环的行为。`--engine=none` 不启动引擎，适合纯逻辑测试。

**Client 测试必须在引擎进程中运行**（`swoole` 或 `workerman`），`none` 模式下由 `requireEngineProcess()` 门禁统一跳过。这类测试用 `StartsLocalServer` 在子进程中拉起本地服务（server 脚本均为原生 socket 实现，由标准 PHP 解释器运行，不依赖 swoole-cli）。

**按测试类分别运行**——同一引擎进程内连续跑多个 Client 测试类会因 `Swoole\Runtime` 与 `Runtime` 全局状态在类间残留而挂起（详见 5.2）：

```bash
php tests/phpunit --engine=swoole --group engine --filter "LarmiasTest\\\\Client\\\\ClientTest"
php tests/phpunit --engine=swoole --group engine --filter "LarmiasTest\\\\Client\\\\HttpClientComponentTest"
php tests/phpunit --engine=swoole --group engine --filter "LarmiasTest\\\\Client\\\\WebSocketClientTest"
php tests/phpunit --engine=swoole --group engine --filter "LarmiasTest\\\\Client\\\\HttpClientTest"
# workerman 同理，把 --engine 换成 workerman
```

`--filter` 参数是正则，命名空间分隔符 `\` 需转义；在 shell 双引号里用 `\\` 表示一层转义。若命令没有匹配到测试（显示 `No tests executed`），优先检查反斜杠层数。本机 engine 进程退出偶发异常，命令偶尔输出为空，重跑一次即可，详见 5.4。

依赖 Swoole 协程/hook 的个别测试（如 `testSwooleClient`、`testCoroutineResponseWithSwoole`）额外用 `requireEngine('swoole')` 限定，在 workerman 下自动跳过。

### 2.5 服务发现（discover）

`tests/bootstrap.php` **默认不执行服务发现**。discover 会拉起子进程扫描整个应用，在部分受限环境（如沙箱）中子进程链路会阻塞，日常跑测试也不需要重写产物。需要刷新 `services.php` / `proxyClassMap.php` / `proxy/` 时，手动运行：

```bash
php tests/discover
```

该脚本设置 `LARMIAS_TEST_DISCOVER=true` 后加载 bootstrap 触发发现；确实需要在某次测试启动时发现，也可显式设置该环境变量：

```bash
LARMIAS_TEST_DISCOVER=true php tests/phpunit --engine=none
```

`none` 模式下 bootstrap 会显式调用 `Application::initialize()`，provider 清单来自 `tests/App/config/app.php` 的 `app.providers`（当前为 DI / Dispatcher / JsonRpc 三个），不依赖 discover 产物，因此默认不 discover 不影响测试。engine 模式由自身运行链路负责发现。新增 none 模式所需 provider 时，改 `app.php` 即可，无需改 bootstrap。

## 3. 编写约定

1. **文件与分组**：测试类文件名以 `Test.php` 结尾，类名与文件名一致；在类上标注 `#[Group('unit'|'engine'|'integration')]`（导入 `PHPUnit\Framework\Attributes\Group`）。缺少分组的类不会按层运行，请务必标注。
2. **基类选择**：
   - `Larmias\Testing\TestCase`（位于 `src/testing/`，可发布）：提供与引擎无关的通用门禁 `requireEngine()`、`requireEngineProcess()`、`requireExtension()`，框架使用者可直接继承。
   - `LarmiasTest\TestCase`（位于 `tests/`，仅本仓库使用）：继承上面的通用基类，额外提供 `container()`、`app()`、`bindSwooleEventLoop()`、`runInCoroutine()`，依赖 `tests/bootstrap.php` 的初始化。
   - 本仓库测试需要容器 / 应用实例 → 继承 `LarmiasTest\TestCase`；模块已有私有基类（如 `LarmiasTest\Cache\TestCase`）时继承它。
   - 测试辅助类（fixture / stub）不要以 `Test.php` 结尾，避免被当作测试加载。
3. **引擎门禁**：依赖特定引擎的测试用 `requireEngine('swoole')` / `requireEngineProcess()`；依赖扩展的用 `requireExtension('redis')`。不满足时会自动 `markTestSkipped`，避免在不支持的环境报错。
4. **本地服务**：需要真实 TCP/HTTP 服务的测试用 `Larmias\Testing\Traits\StartsLocalServer` trait 启停子进程。server 脚本统一放 `tests/Client/server/`（原生 socket 实现，标准 PHP 即可运行），历史脚本归档在 `tests/Client/legacy/`。Client 测试必须在引擎进程运行，用 `requireEngineProcess()` 门禁；`disableTestServersInEngine()` / `skipIfTestServersDisabled()` 仅在没有 `proc_open` 时兜底跳过。
5. **runtime 目录**：测试 runtime 固定为 `tests/App/runtime`（`LARMIAS_RUNTIME_PATH`），与 `engine.php` 的 pid/log 路径一致。引导层默认不执行 discover，也不会清空目录；discover 产物（`services.php`、`proxyClassMap.php`、`proxy/`）由 `php tests/discover` 显式刷新。测试写入文件请使用随机子名或自行清理，避免固定文件名冲突；引擎进程产物（pid/log）由框架自身管理。
6. **代码风格**：遵守仓库 `.php-cs-fixer.php`（PSR-2 + Symfony + PhpCsFixer），`use` 语句按字母序、class → function → const 排列；提交前对改动文件跑 `php vendor/bin/php-cs-fixer fix --config=.php-cs-fixer.php <files>`。

## 4. CI

`.github/workflows/tests.yml` 在 push / PR 变更 `src/`、`tests/`、composer 配置时触发，PHP 8.1 / 8.2 矩阵执行 `composer validate` 与 `composer test`（unit 层）。`integration` 因依赖外部服务，不进入自动门禁，请在本地按上文命令执行。

## 5. 踩坑记录

本章记录在搭建与改造测试体系时实际遇到过的问题，供排障参考。

### 5.1 分组与配置

| 坑 | 原因 | 处理 |
| --- | --- | --- |
| `#[Group]` 标在基类上，子类不生效 | PHPUnit 10 用 `ReflectionClass::getAttributes()` 读取属性，**不沿继承链查找** | 每个具体测试类都要自己标注 `#[Group]`，标在基类无效 |
| 新增测试从来没被跑到 | 旧配置逐文件罗列 + 反向 `exclude`，漏登记的文件永远不进套件 | 现改为整包扫描 `tests/`，只要文件名 `Test.php` 结尾、类名一致、标了 group 就自动纳入 |
| 含 `test*` 方法却从未执行的文件 | `*TestCase.php` 后缀不匹配 `suffix="Test.php"`，被扫描器忽略 | 测试类一律 `Test.php` 结尾；`TestCase` 后缀只留给基类 |
| XML 配置写入 `--engine`、`--group` 等注释后 PHPUnit 拒绝加载 | XML 注释不能包含连续两个连字符 `--` | 配置里的说明不要用 `--` 开头或写命令行参数原文，改述为普通文字 |
| `--group integration` 单独跑时不生效/串跑 | 命令行 `--group` 会**覆盖** XML 里的 `<groups><exclude>`，而非叠加 | 这是有意设计：默认安全（排除 integration），显式 `--group integration` 才能跑它。组合用逗号：`--group unit,engine` |
| 测试类里 `use Larmias\Routing\Group` 后加 `#[Group]` 报冲突 | 被测类 `Group` 与 PHPUnit 属性 `Group` 同名 | 给属性起别名：`use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;`，标注用 `#[PhpUnitGroup('...')]` |
| 子包 `src/testing/composer.json` 与根 PHPUnit 版本不一致 | 曾写 `^9.6`，根为 `^10.1.3`，`cacheDirectory` 等 10.x 配置项在 9.x 下不识别 | 统一到 `^10.1.3`；改子包 composer 配置属常见遗漏点 |

### 5.2 引擎与协程

| 坑 | 原因 | 处理 |
| --- | --- | --- |
| 异步流式测试报 `Stream request requires a coroutine runtime` | `Larmias\Client\Runtime` 的 EventLoop / Timer / Coroutine 是**独立于引擎的一套状态**，引擎启动不会自动填充；旧 `bindSwooleEventLoop()` 在 `engine=swoole` 下直接 return，误以为引擎已绑定 | `bindSwooleEventLoop()` 在 none 和 swoole 下都显式绑定三件套；CoroutineInterface 仅当容器有绑定时才 `setCoroutine` |
| worker 停止时抛 `TimerInterface class not exists`，进程 exit 255 | `Timer::clear()` 这类 facade 依赖接口已绑定到容器；某些路径（group 过滤后无定时器用例、provider 未 boot）下绑定缺失 | 清理前先判断容器 `has()` 绑定再调用，不要裸调 facade |
| workerman 引擎下 swoole 专属测试崩溃（exit 139/255） | 原生 `Swoole\Coroutine\Client`、`SWOOLE_HOOK_ALL`、SSE/分块流依赖 swoole 协程上下文，与 workerman fiber 冲突 | 这类测试加 `requireEngine('swoole')`，在不匹配引擎下自动 skip；通用客户端测试用 `requireEngineProcess()` 只要求"在引擎里" |
| `--engine=none` 下 Client 测试意外执行 | none 模式不启动引擎，Client 测试缺少运行时会误报 | setUp 加 `requireEngineProcess()`，none 下统一 skip |
| 多个 Client 测试类一起跑时卡死/挂起 | 同进程内 `Swoole\Runtime::setHookFlags()` 与 `Runtime` 全局状态在类间残留，`finally` 恢复值取自初始快照 | **按测试类分别运行** engine 测试（见 2.4）；这是一个进程内状态隔离限制，非功能缺陷 |
| `#[Group]` 想靠父基类统一分层 | 同 5.1，属性不继承 | 每个测试类单独标注 |

### 5.3 本地服务

| 坑 | 原因 | 处理 |
| --- | --- | --- |
| server 脚本报 `Could not open input file`，服务起不来 | 旧 `ws_echo_server.php` 用 `Swoole\WebSocket\Server`，必须 swoole-cli 运行；而 swoole-cli 在引擎进程内经 `proc_open` 数组形式拉起时行为异常 | server 脚本统一改为原生 `stream_socket_server` + 手工帧解析，普通 PHP 即可运行；`ws_echo_server.php` 已从 `Swoole\WebSocket\Server` 改写 |
| `LARMIAS_TEST_PHP` 指向 swoole-cli 反而坏事 | 环境预设该变量，trait 旧逻辑优先用它，导致原生 server 脚本拉起失败 | `StartsLocalServer::testPhpBinary()` 改为**优先 PHP_BINARY**，`LARMIAS_TEST_PHP` / `TEST_PHP_BINARY` 降级为显式覆盖 |
| server 脚本移入 `server/` 子目录后 autoload 失效 | 目录深了一层，`dirname(__DIR__, 2)` 不再指向项目根 | 改为 `dirname(__DIR__, 3)`；移动任何脚本后都要复核相对路径 |
| 引擎模式下 `proc_open` 起服务被认为不可用 | trait 旧注释断言"Swoole 要求 proc_open 在协程内调用"，实测现代 Swoole 下类级钩子调用 proc_open 可用 | `disableTestServersInEngine()` 不再按引擎禁用，仅在没有 `proc_open` 时兜底；`skipIfTestServersDisabled()` 文案同步更新 |
| 服务日志无人读导致测试挂死 | `proc_open` 用管道收集 stdout/stderr，子进程写满管道即阻塞 | trait 改为把输出重定向到临时**文件**而非管道 |

### 5.4 工具链与环境

| 坑 | 原因 | 处理 |
| --- | --- | --- |
| discover 拉起的子进程反复递归、测试卡死 | `discover()` 经 `proc_open` 重跑入口脚本，靠 `SCAN_PROC_WORKER` 环境变量短路；受限环境下 `env()` 读不到该变量导致子进程不短路 | 默认关闭 discover（`LARMIAS_TEST_DISCOVER` 开关），需要时用 `php tests/discover` 手动刷新产物 |
| 手写探针脚本触发 discover 无限递归 | `ProcScanHandler` 用 `$_SERVER['SCRIPT_FILENAME']` 作为子进程 stub，探针脚本重复进入 discover | 排障探针不要直接 `require bootstrap` 后调 discover；用正式入口 `tests/phpunit` 复现 |
| composer 脚本在本机报 `php` 命令找不到 | 部分环境 PATH 里没有 `php` | 脚本里用 composer 占位符 `@php` 而非字面 `php` |
| cs-fixer 把 `use` 插到 `declare(strict_types=1)` 之前导致致命错误 | `global_namespace_import` 规则对带 shebang 的脚本处理有问题 | 脚本（如 `tests/discover`）避免引用全局类名，改用字符串/文件存在性判断，与 `tests/phpunit` 风格一致 |
| Edit/脚本改文件风格检查整文件飘红 | Windows 下 LF / CRLF 换行符差异，git 提示 `LF will be replaced by CRLF` | 对改动文件跑一次 `php-cs-fixer fix ...` 规范化即可，非真实改动 |
| 引擎测试进程退出时报 Segmentation fault（exit 139） | 引擎 worker 退出阶段的清理行为，本机环境问题；测试通常已输出 `OK (...)` | 以 PHPUnit 输出的 `OK` / `FAILURES` 为准判断结果，exit code 仅作参考 |
| 运行时 pid / 缓存文件被 git 跟踪 | 早期未忽略 `*.pid` 等产物 | `.gitignore` 补 `*.pid`；已跟踪文件用 `git rm --cached` 从索引移除（保留磁盘文件） |

### 5.5 区分存量失败与改动回归

unit 全量目前有 **25 errors / 40 failures / 23 warnings / 5 skipped（1110 测试）**，这些是仓库**存量问题**（严格类型参数不匹配、源码行为与测试预期不符、部分 facade 未绑定），并非测试体系改造引入。

判断一次改动是否引入回归，**不要只看"有没有失败"，要看失败清单是否变化**。可靠做法：改造前后各跑一次，对比去重后的失败项：

```bash
grep -oE '^[0-9]+\) LarmiasTest\\[^:]+::[^(]+' before.txt | sed 's/^[0-9]*) //' | sort -u > /tmp/list_before.txt
grep -oE '^[0-9]+\) LarmiasTest\\[^:]+::[^(]+' after.txt  | sed 's/^[0-9]*) //' | sort -u > /tmp/list_after.txt
diff /tmp/list_before.txt /tmp/list_after.txt && echo "零回归"
```

历次改造的基线（1110 / 25 / 40 / 23 / 5，断言 2942→2946）均一致；断言数小幅增减来自 provider boot 阶段多做的断言，属良性。改动测试前先记录基线，改完对比，是避免"背锅"存量失败的有效手段。
