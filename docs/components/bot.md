# 智能机器人

`Larmias\Ai\Bot` 负责对接外部机器人平台，目前实现了企业微信智能机器人的 WebSocket 长连接通道：无需公网 IP、不做消息加解密，直接复用一条长连接收发消息。

模块拆成三层：`TransportInterface` 管通道（默认基于 `larmias/client` 的 WebSocket 客户端）、`BotClient` 管协议（认证、心跳、重连、回执与回复队列）、`Reply\*` 管内容（流式、模板卡片、图文混排）。

## 主要特性

- WebSocket 长连接：默认连 `wss://openws.work.weixin.qq.com`，私有部署可改 `ws_url`
- 自动订阅认证、30 秒心跳保活，连续未收到回执自动判定断线
- 指数退避重连（1s → 2s → 4s … 上限 30s），认证失败或被踢下线时停止重连
- 消息分发：`text / image / mixed / voice / file / video` 六种类型分别派发事件
- 流式回复：`StreamSession` 累积增量并自动按 20480 字节截断
- 模板卡片：五种卡片类型的流式构建器，支持流式 + 卡片组合回复与更新卡片
- 主动推送：不依赖回调帧，按 chatid 推送 markdown / 卡片 / 媒体
- 串行回复队列：同一 `req_id` 的回复自动排队，等回执后发下一条
- 媒体能力：临时素材分片上传（512KB × N）、文件下载与 AES-256-CBC 解密

## 前置条件

在企业微信管理后台进入智能机器人配置页，开启「API 模式」并选择「长连接」，拿到两个凭证：

| 凭证 | 说明 |
| --- | --- |
| BotID | 智能机器人唯一标识 |
| Secret | 长连接专用密钥，与 URL 回调模式的 Token / EncodingAESKey 是两套 |

两个注意点：

- 一个机器人同一时间只允许一条有效长连接，新连接完成订阅会踢掉旧连接。高可用请做主备切换，不要多副本同时连接。
- 长连接与「设置接收消息回调地址」互斥，切换模式会让另一种失效。

## 配置

配置位于 `config/ai.php` 的 `bot` 段，可用 `vendor:publish` 生成：

```php
'bot' => [
    'default' => env('AI_BOT', 'wecom'),

    'bots' => [
        'wecom' => [
            'driver' => 'wecom',            // 目前仅支持企业微信智能机器人
            'bot_id' => env('WECOM_BOT_ID', ''),
            'secret' => env('WECOM_BOT_SECRET', ''),
            'ws_url' => 'wss://openws.work.weixin.qq.com',
            'heartbeat_interval' => 30000,  // 毫秒
            'heartbeat_miss_limit' => 2,    // 连续未收到回执多少次判定断线
            'reconnect_interval' => 1000,   // 毫秒，指数退避基数
            'reconnect_max_delay' => 30000,
            'max_reconnect_attempts' => 10, // -1 表示无限重连
            'request_timeout' => 10,        // 秒，认证与命令回执等待时间
            'ack_timeout' => 5,             // 秒，超时取消该请求的排队回复并触发 error
            'max_expired_replies' => 1024,  // 单连接最多保留的超时请求 ID 数
            'max_reply_queue' => 500,       // 同一 req_id 的回复队列上限
            'transport' => [],              // 透传 WebSocket 选项，如 ssl 上下文
        ],
    ],
],
```

也可以按需临时装配：

```php
use Larmias\Ai\Bot\Facade\Bot;

$client = Bot::make('wecom', ['bot_id' => 'BOTID_2', 'secret' => 'SECRET_2']);
```

> 在首次调用 `Bot::client('wecom')` 前可用上例创建临时实例。并行运行多个机器人时，为每个 BotID 配置独立名称。

## 启动连接

`start()` 在后台协程中连接并订阅，认证成功后触发 `authenticated`。启动后需要主动推送时，可在该事件的监听器中调用 `sendMessage()` 或 `uploadMedia()`。

```php
use Larmias\Ai\Bot\Facade\Bot;

$bot = Bot::client();

// 协程环境（Swoole）：后台协程跑接收循环，不阻塞当前逻辑
$bot->start();

// 普通 CLI / 专用进程：阻塞运行，直到断开或重连次数耗尽
$bot->run();
```

已有自定义事件循环或定时器时，可以手动驱动：

```php
$bot->connect();
$timer->tick(100, fn () => $bot->pump(0));
```

`pump()` 处理一次接收 + 心跳检查，超时返回后由调用方决定节奏。

认证期间提前收到的消息和事件在 `authenticated` 后按到达顺序派发。超时请求 ID 超出 `max_expired_replies` 时，客户端关闭旧连接以隔离迟到回执。`run()` 和 `start()` 按重连配置恢复；手动调用 `pump()` 时会收到 `BotException`。

> `reply*` 与 `StreamSession` 依赖接收循环消费回执：只调 `connect()` 而不跑 `start()` / `run()` / `pump()` 时，首帧能发出，但同一 `req_id` 的后续帧会一直排队。

## 事件

```php
use Larmias\Ai\Bot\Message\IncomingMessage;

$bot->on('message', function (IncomingMessage $message, array $frame) {
    echo $message->content();
});

$bot->on('message.text', function (IncomingMessage $message) {
    // 单聊 chatId() 为 userid，群聊为 chatid
    $isGroup = $message->isGroup();
});

$bot->on('event.enter_chat', function ($event) use ($bot) {
    // 进入会话后需在 5 秒内回复欢迎语
    $bot->replyWelcome($event, '你好，我可以帮你查订单。');
});
```

完整事件名：

| 事件 | 说明 |
| --- | --- |
| `message` | 收到任意消息，回调 `IncomingMessage` |
| `message.text` / `.image` / `.mixed` / `.voice` / `.file` / `.video` | 按类型细分 |
| `event` | 收到任意事件，回调 `IncomingEvent` |
| `event.enter_chat` | 用户当天首次进入单聊 |
| `event.template_card_event` | 卡片按钮点击，含 `eventKey()` 与 `taskId()` |
| `event.feedback_event` | 用户对回复的反馈 |
| `event.disconnected_event` | 被新连接踢下线（不再自动重连） |
| `connected` / `authenticated` | 连接建立 / 订阅成功 |
| `disconnected` | 连接断开，参数为原因 |
| `reconnecting` | 开始重连，参数为第几次 |
| `error` | 异常，参数为 `Throwable` |

## 流式回复

流式消息的 `content` 是全量内容而不是增量，`StreamSession` 负责累积并保证不超过 20480 字节；从首次推送到 `finish` 必须在 10 分钟内结束。

```php
use Larmias\Ai\Facade\Ai;
use Larmias\Ai\Bot\Message\IncomingMessage;

$bot->on('message.text', function (IncomingMessage $message) use ($bot) {
    $session = $bot->stream($message);

    foreach (Ai::stream($message->content()) as $chunk) {
        $session->push($chunk->content);
    }

    $session->finish();
});
```

需要底层控制时直接用 `replyStream()`：

```php
$bot->replyStream($message, 'stream_id', '正在查询…', false);
$bot->replyStream($message, 'stream_id', '查询完成', true, [
    \Larmias\Ai\Bot\Reply\ImageItem::fromFile('/path/report.png'),
]);
```

图文混排（`msg_item`）只在 `finish = true` 时生效，单图编码前不超过 10M。`hasPendingReply()` 可判断上一条回复是否还在等回执，流式高频推送时可据此跳过中间帧。

## 模板卡片

```php
use Larmias\Ai\Bot\Reply\TemplateCard;

$card = TemplateCard::buttonInteraction()
    ->mainTitle('审批通知', '来自报销流程')
    ->subTitleText('请选择处理方式')
    ->addHorizontalContent('申请人', '张三')
    ->addButton('通过', 'approve', 1)
    ->addButton('驳回', 'reject', 2)
    ->taskId('task-1');

$bot->replyTemplateCard($message, $card);

// 用户点击按钮后更新卡片，task_id 必须与回调一致
$bot->on('event.template_card_event', function ($event) use ($bot, $card) {
    if ($event->eventKey() === 'approve') {
        $bot->updateTemplateCard($event, $card->mainTitle('已通过')->merge([
            'task_id' => $event->taskId(),
        ]));
    }
});
```

五种卡片类型分别对应 `textNotice()`、`newsNotice()`、`buttonInteraction()`、`voteInteraction()`、`multipleInteraction()`；协议新增字段用 `merge()` 透传。

流式 + 卡片组合回复：

```php
$bot->replyStreamWithCard($message, 'stream-1', '正在生成结果…', false, [
    'card' => $card,
]);
```

## 主动推送

`chatid` 单聊填 userid、群聊填 chatid，无需回调帧：

```php
$bot->sendMessage('USERID', [
    'msgtype' => 'markdown',
    'markdown' => ['content' => '**日报**：今日处理 12 单'],
]);

$bot->sendMessage('CHATID', $card);
```

会话发消息有限制（30 条/分钟、1000 条/小时），批量推送请自行限流。

## 媒体素材

回复图片 / 文件 / 语音 / 视频需要先上传临时素材，返回的 `media_id` 3 天内有效：

```php
$media = $bot->uploadMediaFile('/path/report.pdf', 'file');

$bot->replyMedia($message, 'file', $media['media_id']);
$bot->sendMediaMessage('USERID', 'image', $bot->uploadMediaFile('/path/a.png', 'image')['media_id']);
```

上传按 512KB 分片（最多 100 片，约 50MB），分片失败自动重试两次。

收到的文件是加密的，`aeskey` 每条链接独立、5 分钟内有效，拿到后应立即下载解密：

```php
$bot->on('message.file', function ($message) use ($bot) {
    $file = $message->file();
    if ($file === null) {
        return;
    }

    $result = $bot->download($file);   // ['content' =>..., 'filename' => 'report.pdf']
    file_put_contents('/tmp/' . ($result['filename'] ?? 'file'), $result['content']);
});
```

解密由 `Support\Crypto` 完成：AES-256-CBC，IV 取 aeskey 前 16 字节，PKCS#7 填充至 32 字节倍数。

## 与 AI 结合

```php
use Larmias\Ai\Facade\Ai;

$bot->on('message.text', function (IncomingMessage $message) use ($bot) {
    $session = $bot->stream($message);

    foreach (Ai::stream($message->content()) as $chunk) {
        $session->push($chunk->content);
    }

    $session->finish();
});
```

## 注意事项

- 长连接是单连接模型，多副本部署必须做主备选举，否则会互相踢下线。
- 回调回复必须透传回调帧的 `req_id`，`BotClient` 的 `reply*` 方法已自动处理。
- 认证被拒绝（`BotAuthException`）属于凭证错误，不会重试；连接被踢下线后也不会自动重连。
- 监听器中抛出的异常会被捕获并派发到 `error` 事件，不会中断接收循环；耗时任务请投递到队列，避免阻塞其它消息。
