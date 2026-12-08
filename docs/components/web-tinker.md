# Web Tinker

Web Tinker 把 PsySH 交互环境搬到浏览器：在网页编辑器里执行 PHP 代码，直接在已启动的应用上下文中查看返回值与输出。类别名与展示器复用 [Tinker](./tinker.md) 的配置（`config/tinker.php` 中的 `alias`、`dont_alias`、`casters`）。

::: danger 仅在开发/内网环境启用
页面允许执行任意 PHP 代码，等同于一个远程代码执行入口，**严禁在生产环境开放**。
:::

## 安装

```bash
composer require larmias/web-tinker
```

服务提供者由 `extra.larmias.providers` 自动注册。本包未声明 `psy/psysh` 依赖，需自行安装：

```bash
composer require psy/psysh
```

发布配置：

```bash
php bin/larmias vendor:publish -p Larmias\WebTinker\Providers\WebTinkerServiceProvider
```

已存在 `config/web-tinker.php` 时加 `-f` 覆盖。

## 配置

```php
<?php

use Larmias\WebTinker\Middleware\Authorize;
use Larmias\WebTinker\OutputModifiers\PrefixDateTime;
use function Larmias\Support\env;

return [
    'path' => '/tinker',
    'server' => 'http',
    'theme' => 'auto',
    'enabled' => env('APP_DEBUG', false),
    'output_modifier' => PrefixDateTime::class,
    'middleware' => [Authorize::class],
    'config_file' => env('PSYSH_CONFIG'),
];
```

| 配置 | 默认 | 说明 |
| --- | --- | --- |
| `path` | `/tinker` | 访问路径前缀，页面实际地址为 `{path}/`，建议以 `/` 开头，可含多级（如 `/dev/tinker`） |
| `server` | `http` | 路由注册到哪个 server，需与引擎配置中的 worker 名一致，否则页面不可访问 |
| `theme` | `auto` | 页面主题：`auto` / `light` / `dark` |
| `enabled` | `env('APP_DEBUG', false)` | 启用开关，**仅由 `Authorize` 中间件读取**，关闭时页面与接口返回 403 |
| `output_modifier` | `PrefixDateTime::class` | 输出处理器，需实现 `OutputModifier` 接口 |
| `middleware` | `[Authorize::class]` | 套用到全部 Tinker 路由的 PSR-15 中间件 |
| `config_file` | `env('PSYSH_CONFIG')` | PsySH 配置文件，相对应用根目录，用于微调 PsySH；为空则用其默认配置 |

## 使用

### 访问

启动应用后打开 `http://<host>:<port>/tinker/`。地址由 `path` 决定，**结尾斜杠不可省略**（`/tinker` 会 404）；页面与执行接口位于同一地址。

宽屏为左右分栏（左输入、右输出），窄屏自动改为上下排列，中间分隔条可拖动调整比例。

### 编辑器与输出

- 直接书写 PHP 代码，不需要 `<?php` 标签；
- `Ctrl + Enter`（macOS 为 `Cmd + Enter`）执行；
- 代码自动保存在浏览器 `localStorage`（键 `tinker-tool`），刷新后恢复；
- 输出区以纯文本展示 `echo`、`printf`、`var_dump()` 的内容，以及最后一个表达式的返回值（前缀 `= `）；
- 执行出错时异常信息打印在输出区，HTTP 状态仍为 200；
- **每次执行相互独立**：上一段代码定义的变量在下一段不可见，需要跨请求留存的数据请写入缓存或数据库。

代码运行在应用容器内，可直接调用 `app()`、`config()`、`make()` 以及数据库、Redis 等常驻服务。

::: warning 几个易踩的坑
- `dump()`（Symfony VarDumper）直接写到服务端标准输出，**不会出现在页面**，请改用 `var_dump()`；
- 不要执行 `dd()`、`exit`、`die`，它们会终止当前 worker 进程（由引擎重新拉起）；
- 输出区只保留最近一次执行的结果，新结果会整体替换旧结果。
:::

### URL 参数

| 参数 | 示例 | 说明 |
| --- | --- | --- |
| `theme` | `/tinker/?theme=dark` | 临时覆盖主题，不影响配置文件 |
| `path` | `/tinker/?path=/dev/tinker` | 覆盖页面内静态资源地址前缀，一般无需使用 |

## 主题与样式

`light` 固定浅色、`dark` 固定深色，`auto`（默认）跟随系统深色偏好切换。

`app.css` / `app.js` 由组件自带路由提供（`{path}/public/`），无需发布静态资源；如需调整外观，可覆盖 `app.css` 中的 `--color-*` 变量（`--color-background`、`--color-text`、`--color-gutter` 等）。

## 接口调用

页面本身也是向该地址 POST 代码，因此脚本或其他工具可直接调用：`POST {path}/`，请求体包含 `code` 字段（表单或 JSON 均可），请求同样受 `middleware` 约束，响应为 `output_modifier` 处理后的字符串。

```bash
curl -X POST http://127.0.0.1:9501/tinker/ \
  -H 'Content-Type: application/json' \
  -d '{"code":"app()->getRootPath();"}'
```

默认处理器 `PrefixDateTime` 会在结果前插入时间：

```html
<span class="text-dimmed">2026-12-08 20:30:00</span><br>= "/path/to/app"
```

响应字符串按 HTML 片段渲染并经前端净化，因此处理器可以插入 `<span>`、`<br>` 等标签控制样式。缺少 `code` 字段会触发服务端异常。

## 输出处理器

处理器对每次执行结果做统一加工，例如截断超长输出或包一层容器：

```php
namespace App\Support;

use Larmias\WebTinker\OutputModifiers\OutputModifier;

class TrimOutput implements OutputModifier
{
    public function modify(string $output = ''): string
    {
        return mb_strlen($output) > 4000
            ? mb_substr($output, 0, 4000) . "\n…（输出已截断）"
            : $output;
    }
}
```

在配置中替换类名即可生效：`'output_modifier' => TrimOutput::class`。

## 安全建议

1. 保持 `enabled` 依赖 `APP_DEBUG`，并确保生产环境 `APP_DEBUG=false`；
2. **不要从 `middleware` 中移除 `Authorize`**——`enabled` 只由它检查，移除后等于永久开启；
3. 在 `middleware` 中追加自己的鉴权中间件，例如登录校验、角色限制或 IP 白名单；
4. 仅在本地或内网环境暴露该路径，不要发布到公网；
5. 修改 `path` 只能降低被扫描到的概率，不能替代鉴权。
