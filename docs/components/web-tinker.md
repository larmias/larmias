# Web Tinker

Web Tinker 提供浏览器版的 PsySH 交互环境，可在网页中执行 PHP 代码查看应用状态。它复用[命令行 Tinker](./tinker.md) 的类别名与展示器能力。

::: danger 安全警告
Web Tinker 允许在浏览器执行任意 PHP 代码，等同于远程代码执行入口。默认 `enabled` 取 `APP_DEBUG`，且内置 `Authorize` 中间件按该开关返回 403。**严禁在生产环境启用**，并务必配合自己的鉴权中间件。
:::

## 安装与配置

```bash
composer require larmias/web-tinker
php bin/larmias vendor:publish
```

`config/web-tinker.php`：

```php
<?php

use Larmias\WebTinker\Middleware\Authorize;
use Larmias\WebTinker\OutputModifiers\PrefixDateTime;
use function Larmias\Support\env;

return [
    'path' => '/tinker',                    // 页面路径
    'server' => 'http',                     // 注册路由所属 server
    'theme' => 'auto',                      // auto / light / dark
    'enabled' => env('APP_DEBUG', false),   // 总开关
    'output_modifier' => PrefixDateTime::class,
    'middleware' => [Authorize::class],
    'config_file' => env('PSYSH_CONFIG'),   // PsySH 配置文件（相对应用根）
];
```

| 键 | 默认 | 说明 |
| --- | --- | --- |
| `path` | `/tinker` | Web Tinker 路由前缀 |
| `server` | `http` | 通过 `Router::addServer()` 注册到哪个 server |
| `theme` | `auto` | 前端主题：`auto` / `light` / `dark` |
| `enabled` | `env('APP_DEBUG', false)` | 是否启用，由 `Authorize` 中间件检查 |
| `output_modifier` | `PrefixDateTime::class` | 输出处理器 |
| `middleware` | `[Authorize::class]` | 应用到所有 Tinker 路由的中间件 |
| `config_file` | `env('PSYSH_CONFIG')` | PsySH 配置文件路径（相对应用根目录） |

## 工作机制

### 路由注册

`RegisterRoutesListener` 监听 `BootApplication` 事件，在应用启动时注册三条路由（均套用 `middleware` 配置）：

| 方法 | 路径 | 处理器 |
| --- | --- | --- |
| GET | `{path}/` | `WebTinkerController@index` 渲染页面 |
| POST | `{path}/` | `WebTinkerController@execute` 执行代码 |
| GET | `{path}/public/{file}` | `WebTinkerController@renderStaticFile` 输出 app.css / app.js |

### 执行流程

```
浏览器提交 code
  ↓
WebTinkerController::execute() → make(Tinker::class)
  ↓
Tinker::execute($phpCode)
  ├─ removeComments()      → token_get_all 去掉注释与 PHP 标签
  ├─ shell->addCode()      → 注入 PsySH Shell
  ├─ ExecutionClosure::execute()
  ├─ cleanOutput()         → 去除 PsySH 标记、ANSI 颜色码、首末行
  └─ OutputModifier::modify()
  ↓
返回字符串作为响应
```

`Tinker` 构造时用 `BufferedOutput` 收集输出，PsySH 配置关闭更新检查、历史文件指向 `/dev/null`（Windows 为 `null`），并复用 Tinker 组件的展示器。若 `vendor/composer/autoload_classmap.php` 存在，会注册 `ClassAliasAutoloader` 支持短类名。

### 输出处理器

实现 `Larmias\WebTinker\OutputModifiers\OutputModifier`：

```php
interface OutputModifier
{
    public function modify(string $output = ''): string;
}
```

默认 `PrefixDateTime` 在输出前加上当前时间：

```html
<span class="text-dimmed">2026-12-07 18:00:00</span><br>原输出
```

自定义后只需在配置中替换 `output_modifier` 类名。

## 安全建议

1. 保持 `enabled` 依赖 `APP_DEBUG`，并确保生产环境 `APP_DEBUG=false`；
2. 在 `middleware` 中加入自己的身份认证/权限校验中间件（如只允许特定角色）；
3. 不要把 `path` 设为容易被扫描的常见路径；
4. 由于组件允许执行任意代码，不建议在公网可访问的服务器上启用。
