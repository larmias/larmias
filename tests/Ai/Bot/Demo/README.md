# 企业微信机器人控制台（Bot 模块案例）

基于 `Larmias\Ai\Bot` 的企业微信智能机器人长连接，配一个浏览器控制台：实时看消息、手动回消息。
只支持 Swoole 引擎，没有本地模拟，必须配置真实凭证才能启动。

## 前置条件

1. PHP >= 8.1，已安装 `swoole` 扩展
2. 企业微信管理后台 → 智能机器人 → 开启「API 模式」，选择「长连接」，拿到两个凭证：

| 凭证 | 说明 |
| --- | --- |
| BotID | 机器人唯一标识 |
| Secret | 长连接专用密钥，与 URL 回调模式的 Token / EncodingAESKey 是两套 |

> 一个机器人同一时间只允许一条长连接，新连接会踢掉旧连接。本地调试不要同时开两个进程。

## 配置

```bash
export WECOM_BOT_ID=你的机器人ID
export WECOM_BOT_SECRET=你的长连接密钥
```

可选：

| 变量 | 默认值 | 说明 |
| --- | --- | --- |
| `WECOM_BOT_WS_URL` | `wss://openws.work.weixin.qq.com` | 私有部署的长连接地址 |
| `BOT_DEMO_HOST` | `127.0.0.1` | 监听地址 |
| `BOT_DEMO_PORT` | `9603` | 页面端口 |
| `BOT_DEMO_WS_PORT` | `9604` | 控制台 WebSocket 端口 |
| `BOT_DEMO_MEDIA` | `tests/App/runtime/bot-demo/media` | 收到的图片 / 文件落盘目录 |

## 启动

两个独立入口，分别启动：

```bash
# 终端 1：页面服务
php tests/Ai/Bot/Demo/http_server.php

# 终端 2：控制台 WebSocket + 机器人长连接
php tests/Ai/Bot/Demo/ws_server.php
```

打开 <http://127.0.0.1:9603>。缺少凭证时两个进程都会直接退出并打印配置指引。

## 两个服务的分工

| 入口 | worker 名 | 端口 | 职责 |
| --- | --- | --- | --- |
| `http_server.php` | `bot-demo-http` | 9603 | 只返回 `index.html`，不持有任何机器人状态 |
| `ws_server.php` | `bot-demo-ws` | 9604 | 持有机器人长连接、消息缓冲、所有控制台连接 |

WS 服务在 Swoole 下只处理 `/` 的升级请求，不能返回静态页，所以页面必须由独立的 HTTP 服务提供。
所有动态操作（状态、历史、回复）都走 WebSocket，HTTP 侧没有需要跨进程共享的状态。

WS 服务固定 `count = 1`：同一个 BotID 只允许一条长连接，多进程会互相踢下线。

## 界面

- 顶部：连接状态、BotID、收发计数、连接 / 断开 / 清空
- 中间：消息流，入站靠左、出站靠右；点气泡选中消息，展开「原始帧」看完整回调
- 媒体消息：收到图片 / 语音 / 文件 / 视频会**自动下载并解密**，图片显示缩略图，其它类型给下载链接
- 底部：回复输入框，两种发送方式
  - **主动推送**：`sendMessage(chatid, ...)`，消息类型必须是 `markdown`，不受回调窗口限制，手动回复默认用这个
  - **引用回复**：`replyMessage(...)`，消息类型 `text`，透传回调的 `req_id`，需要在收到回调后尽快发出
- 右侧：协议日志（连接、重连、回执异常、错误）

## 控制台协议

浏览器用原生 `WebSocket`，不依赖 socket.io。

上行：

```json
{"action":"bootstrap"}
{"action":"reply","id":12,"text":"你好","mode":"send"}
{"action":"connect"}
{"action":"disconnect"}
{"action":"clear"}
{"action":"ping"}
```

下行：

```json
{"event":"bootstrap","data":{"status":{},"messages":[],"logs":[]}}
{"event":"message","data":{"seq":12,"direction":"in","type":"file","content":"[文件] a.pdf","media":{"state":"pending"}}}
{"event":"message.update","data":{"seq":12,"media":{"state":"ready","name":"a.pdf","size":1024,"url":"/media?id=msg-1"}}}
{"event":"status","data":{"state":"connected","authenticated":true}}
{"event":"log","data":{"level":"error","text":"...","time":1733733000.12}}
{"event":"clear","data":{"time":1733733000.12}}
{"event":"pong","data":{"time":1733733000.12}}
```

`status.state` 取值：`idle` / `connecting` / `connected` / `reconnecting` / `disconnected` / `stalled` / `failed`。

`media.state` 取值：`pending`（下载中）/ `ready`（已落盘，带 `url`）/ `error`（失败原因在 `error` 字段）。

## 媒体文件

收到 `image` / `voice` / `file` / `video` 会立刻下载并解密，落盘到 `BOT_DEMO_MEDIA`（默认 `tests/App/runtime/bot-demo/media`）：

```
media/
└── {消息id}/
    ├── 2026 年度报告(终版).pdf     ← 保留原始文件名
    └── meta.json                  ← 原始名、大小、时间
```

- 文件名保留原始名称，只去掉路径分隔符、Windows 非法字符（`\ / : * ? " < > |`）和控制字符，中文、空格、括号等原样保留
- 同一消息目录下重名不覆盖，自动追加 `(1)`、`(2)`
- 按消息 id 分目录，既避免不同消息的文件互相覆盖，也让 HTTP 进程能按 id 定位
- 文件名优先取下载响应的 `Content-Disposition`，取不到再看回调帧的 `file.filename` / `file.name`，最后按类型给默认名（`image.jpg` / `voice.amr` / `video.mp4` / `file.bin`）

页面通过 HTTP 服务下载：

```
GET /media?id={消息id}
```

要点：

- 企业微信给的下载地址和 `aeskey` **只有 5 分钟有效**，所以必须在收到回调时立刻下载，不能等用户点链接
- 内容是 AES-256-CBC 加密的，`$bot->download($media)` 负责下载 + 解密
- 单个文件上限 20MB，超过会跳过保存并在日志里提示（`download()` 返回的是整块字符串，大文件会占内存）
- HTTP 服务按 `{id}` 目录 + `meta.json` 定位文件，两个进程不共享内存；id 与文件名都做了清洗，避免路径穿越

## 实现要点

- **TLS 握手必须关掉 Swoole 的 SSL hook**。`wss://` 连接在协程里会走 Swoole 自带 SSL，它不读系统证书库，握手直接报
  `ssl_verify() ERRNO 1014: unable to get local issuer certificate` 并无限重试，界面就永远停在「连接中」。
  所以 `ws_server.php` 里驱动设置是 `'swoole_hook_flags' => SWOOLE_HOOK_ALL & ~SWOOLE_HOOK_SSL`，由 PHP OpenSSL 完成握手。
  握手那一下会阻塞，之后收发仍然走协程。
- `Runtime::setEventLoop/setTimer/setCoroutine` 必须在创建 Bot 客户端之前调用。`WebSocketTransport` 构造时据此决定异步模式，拿不到事件循环会退回同步阻塞读。
- 用 `$bot->start()` 而不是 `pump()`：Swoole 有协程，心跳、指数退避重连、被踢下线判定都由模块内部处理。
- 发送回复走独立协程。`sendMessage()` 内部会等待命令回执，放在控制台的读循环里会卡住当前连接。
- `sendMessage()` 的 chatid 取 `chatId() ?? userId()`：单聊时 chatid 通常就是 userid。
- **两种发送的消息类型不同**：`aibot_send_msg`（主动推送）只接受 `markdown` / 模板卡片 / 媒体，传 `text` 会返回
  `40008 invalid message type`；`aibot_respond_msg`（引用回复）才用 `text`。
- 认证阶段有 15 秒看门狗，超时会把状态置为 `stalled` 并打印提示，不会让界面一直显示连接中。
- 日志保留最近 200 条并随 `bootstrap` 下发，页面晚连也能看到之前的失败原因。
- 媒体下载放在独立协程里，不阻塞接收循环；下载完成通过 `message.update` 回填，页面只替换文件区块。

## 排错

连接问题先跑探测脚本。它不启动服务，用同步传输直接连一次并完成订阅认证，能区分「网络/凭证问题」和「服务集成问题」：

```bash
php tests/Ai/Bot/Demo/probe.php
```

| 输出 | 含义 |
| --- | --- |
| `[ok] 认证成功` | 凭证与网络正常，问题在两个服务里 |
| `BotAuthException ... 853000` | 凭证错误（BotID / Secret 不匹配） |
| 卡住超过 10 秒 | 网络不通或 `ws_url` 不可达 |

服务日志会同时打到终端和页面日志面板，终端里带 `[时间][级别]` 前缀。

| 现象 | 原因 |
| --- | --- |
| 启动即退出，提示缺少凭证 | `WECOM_BOT_ID` / `WECOM_BOT_SECRET` 没设置，两个入口都会校验 |
| 状态一直「连接中」 | 网络不通或 `ws_url` 错误；15 秒后看门狗会转为「连接超时」并打印原因 |
| 状态「连接超时」且日志有 `ssl_verify ERRNO 1014` | Swoole 协程 SSL 校验证书失败，确认驱动设置里保留了 `~SWOOLE_HOOK_SSL` |
| 状态「认证失败」 | 凭证错误。认证失败不会自动重连，改完凭证后点「连接」 |
| 日志出现「被新连接踢下线」 | 同一个 BotID 在别处也连了（常见于旧进程没退干净），关掉另一处再点「连接」 |
| 启动报端口占用 | 旧进程还在跑，先结束占用 9603 / 9604 的进程 |
| 页面能开但一直「控制台已断开」 | `ws_server.php` 没启动或 9604 被占用，看 `tests/App/runtime/bot-demo-ws.log` |
| 页面 404 / 打不开 | `http_server.php` 没启动，或改过 `BOT_DEMO_PORT` 后没同步访问端口 |
| 发送失败：命令回执错误 | 常见于主动推送频控（30 条/分钟），稍后再试 |
| 发送失败 40008 invalid message type | 主动推送用了 `text`，改成 `markdown`；引用回复才用 `text` |
| 文件显示「文件不可用」 | 下载地址已过期（超过 5 分钟）、网络不通，或超过 20MB 上限 |
| 下载链接 404 | `http_server.php` 没启动，或 `BOT_DEMO_MEDIA` 改过但两个进程配置不一致 |

## 已知限制

- 消息与状态都在 WS worker 内存里，最多保留 500 条，进程重启即清空
- 手动回复依赖控制台在线；页面关掉后机器人仍保持连接，但没人能回消息
- 媒体文件落盘后不会自动清理，需要定期清理 `BOT_DEMO_MEDIA` 目录
- 单文件上限 20MB，且整块读进内存；要传大文件得改成流式写盘
