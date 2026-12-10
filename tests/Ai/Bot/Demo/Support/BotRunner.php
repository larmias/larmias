<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Bot\Demo\Support;

use Larmias\Ai\Bot\Contracts\BotClientInterface;
use Larmias\Ai\Bot\Contracts\BotManagerInterface;
use Larmias\Ai\Bot\Exceptions\BotAuthException;
use Larmias\Ai\Bot\Message\IncomingEvent;
use Larmias\Ai\Bot\Message\IncomingMessage;
use Larmias\Ai\Bot\Message\MediaRef;
use Larmias\Ai\Bot\Protocol;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\TimerInterface;
use Throwable;

use function array_slice;
use function bin2hex;
use function count;
use function is_string;
use function microtime;
use function random_bytes;
use function sprintf;

/**
 * 机器人连接生命周期与消息桥接。
 *
 * 运行在 WS worker 内，是这条长连接的唯一持有者：
 * 事件回调在接收协程里执行，回复发送另开协程，避免阻塞控制台的读循环。
 */
final class BotRunner
{
    private ?BotClientInterface $bot = null;

    private bool $attached = false;

    /** idle|connecting|connected|reconnecting|disconnected|failed */
    private string $state = 'idle';

    private int $attempt = 0;

    private bool $kicked = false;

    private int $watchdogToken = 0;

    private ?string $lastError = null;

    /** @var array<string, int> */
    private array $counters = ['in' => 0, 'out' => 0, 'errors' => 0];

    /** @var array<int, IncomingMessage> seq => 原始消息，供引用回复使用 */
    private array $incoming = [];

    public function __construct(
        private readonly ContainerInterface $container,
        private readonly MessageStore $store,
        private readonly ConsoleHub $hub,
        private readonly MediaStore $media,
    ) {
    }

    public function start(): void
    {
        if ($this->state === 'connecting' || $this->state === 'connected' || $this->state === 'reconnecting') {
            return;
        }

        try {
            $bot = $this->bot();
            $this->attach($bot);
        } catch (Throwable $e) {
            $this->fail($e);

            return;
        }

        $this->state = 'connecting';
        $this->lastError = null;
        $this->kicked = false;
        $this->broadcastStatus();

        try {
            $bot->start();
            $this->armWatchdog();
        } catch (Throwable $e) {
            $this->fail($e);
        }
    }

    public function reconnect(): void
    {
        try {
            $this->bot()->disconnect();
        } catch (Throwable) {
            // 已经断开时忽略
        }

        $this->state = 'connecting';
        $this->attempt = 0;
        $this->kicked = false;
        $this->lastError = null;
        $this->broadcastStatus();

        try {
            $this->bot()->start();
            $this->armWatchdog();
        } catch (Throwable $e) {
            $this->fail($e);
        }
    }

    public function disconnect(): void
    {
        try {
            $this->bot()->disconnect();
        } catch (Throwable $e) {
            $this->log('error', '断开连接失败：' . $e->getMessage());
        }

        $this->state = 'disconnected';
        $this->broadcastStatus();
    }

    /**
     * 发送回复。send 为主动推送，reply 为带 req_id 的引用回复。
     */
    public function reply(int $seq, string $text, string $mode): void
    {
        $message = $this->incoming[$seq] ?? null;

        if ($message === null) {
            $this->log('warn', sprintf('找不到序号 %d 的原始消息，可能已滚出缓冲，请改用主动推送。', $seq));

            return;
        }

        $bot = $this->bot();

        if (! $bot->isAuthenticated()) {
            $this->log('error', '当前未认证，无法发送消息。');

            return;
        }

        $chatId = $message->chatId() ?? $message->userId();

        // 主动推送（aibot_send_msg）只接受 markdown / 模板卡片 / 媒体，
        // 传 text 会被服务端拒绝：40008 invalid message type。
        // 引用回复（aibot_respond_msg）才用 text。
        $body = $mode === 'reply'
            ? ['msgtype' => Protocol::MSG_TEXT, 'text' => ['content' => $text]]
            : ['msgtype' => Protocol::REPLY_MARKDOWN, 'markdown' => ['content' => $text]];

        // command() 会等待回执，放到独立协程执行，避免阻塞当前控制台连接的读循环
        $this->coroutine()->create(function () use ($bot, $message, $body, $chatId, $text, $mode): void {
            try {
                $ok = $mode === 'reply'
                    ? $bot->replyMessage($message, $body)
                    : $bot->sendMessage($chatId, $body);

                $this->recordOut($chatId, $text, $mode, $ok, $ok ? null : '服务端未接受该消息');
            } catch (Throwable $e) {
                $this->recordOut($chatId, $text, $mode, false, $e->getMessage());
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        return [
            'state' => $this->state,
            'connected' => $this->bot?->isConnected() ?? false,
            'authenticated' => $this->bot?->isAuthenticated() ?? false,
            'bot_id' => DemoConfig::botId(),
            'attempt' => $this->attempt,
            'kicked' => $this->kicked,
            'last_error' => $this->lastError,
            'counters' => $this->counters,
            'time' => microtime(true),
        ];
    }

    private function bot(): BotClientInterface
    {
        return $this->bot ??= $this->container->get(BotManagerInterface::class)->client(DemoConfig::BOT);
    }

    private function coroutine(): CoroutineInterface
    {
        return $this->container->get(CoroutineInterface::class);
    }

    private function attach(BotClientInterface $bot): void
    {
        if ($this->attached) {
            return;
        }

        $this->attached = true;

        $bot->on('connected', function (): void {
            $this->state = 'connecting';
            $this->log('info', 'WebSocket 已连接，正在订阅认证…');
            $this->broadcastStatus();
        });

        $bot->on('authenticated', function (): void {
            $this->state = 'connected';
            $this->attempt = 0;
            $this->lastError = null;
            ++$this->watchdogToken;
            $this->log('info', '订阅认证成功，开始接收消息');
            $this->broadcastStatus();
        });

        $bot->on('disconnected', function (mixed $reason = null): void {
            if ($this->state === 'failed') {
                return;
            }

            $this->state = 'disconnected';
            $this->log('warn', '连接已断开：' . (is_string($reason) ? $reason : '未知原因'));
            $this->broadcastStatus();
        });

        $bot->on('reconnecting', function (mixed $attempt = 0): void {
            $this->state = 'reconnecting';
            $this->attempt = (int) $attempt;
            $this->log('info', sprintf('第 %d 次重连中…', $this->attempt));
            $this->broadcastStatus();
        });

        $bot->on('error', function (mixed $error): void {
            ++$this->counters['errors'];

            $message = $error instanceof Throwable ? $error->getMessage() : (string) $error;
            $this->lastError = $message;
            $this->log('error', $message);

            if ($error instanceof BotAuthException) {
                $this->state = 'failed';
                $this->log('error', '凭证校验失败，自动重连已停止，请检查 WECOM_BOT_ID / WECOM_BOT_SECRET。');
            }

            $this->broadcastStatus();
        });

        $bot->on('message', function (IncomingMessage $message): void {
            $this->onMessage($message);
        });

        $bot->on('event', function (IncomingEvent $event): void {
            $this->onEvent($event);
        });

        $bot->on('event.' . Protocol::EVENT_DISCONNECTED, function (): void {
            $this->kicked = true;
            $this->state = 'disconnected';
            $this->log('warn', '连接已被新连接踢下线，自动重连已停止。');
            $this->broadcastStatus();
        });
    }

    private function onMessage(IncomingMessage $message): void
    {
        ++$this->counters['in'];

        $isMedia = Protocol::isMediaType($message->type());

        $record = $this->store->append([
            'id' => $message->id() !== '' ? $message->id() : 'msg-' . bin2hex(random_bytes(6)),
            'kind' => 'message',
            'direction' => 'in',
            'type' => $message->type(),
            'content' => $this->preview($message),
            'chat_id' => $message->chatId() ?? $message->userId(),
            'chat_type' => $message->chatType() ?? '',
            'user_id' => $message->userId(),
            'req_id' => $message->reqId(),
            'raw' => $message->toArray(),
            'media' => $isMedia ? ['state' => 'pending'] : null,
        ]);

        $this->incoming[$record['seq']] = $message;

        if (count($this->incoming) > 200) {
            $this->incoming = array_slice($this->incoming, -200, null, true);
        }

        $this->hub->broadcast('message', $record);
        $this->broadcastStatus();

        // 下载地址与 aeskey 只有 5 分钟有效，必须收到就下载，不能等用户点下载
        if ($isMedia) {
            $this->coroutine()->create(function () use ($record, $message): void {
                $this->fetchMedia((int) $record['seq'], (string) $record['id'], $message);
            });
        }
    }

    /**
     * 下载并解密媒体文件，落盘后回填消息记录。
     */
    private function fetchMedia(int $seq, string $id, IncomingMessage $message): void
    {
        $media = $this->mediaOf($message);

        if ($media === null) {
            $this->patchMedia($seq, ['state' => 'error', 'error' => '回调里没有可用的下载地址']);

            return;
        }

        try {
            $result = $this->bot()->download($media);

            $filename = (string) ($result['filename'] ?? '');

            // Content-Disposition 里没有文件名时，回落到回调帧上的字段
            if ($filename === '') {
                $node = $message->raw()[$message->type()] ?? null;
                $filename = is_array($node) ? (string) ($node['filename'] ?? $node['name'] ?? '') : '';
            }

            if ($filename === '') {
                $filename = $this->defaultFilename($message->type());
            }

            $saved = $this->media->save($id, (string) $result['content'], $filename);
            $saved['state'] = 'ready';

            $this->patchMedia($seq, $saved);
            $this->log('info', sprintf('已保存媒体文件 %s（%d 字节）', $saved['name'], $saved['size']));
        } catch (Throwable $e) {
            $this->patchMedia($seq, ['state' => 'error', 'error' => $e->getMessage()]);
            $this->log('error', '媒体文件下载失败：' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $media
     */
    private function patchMedia(int $seq, array $media): void
    {
        $record = $this->store->update($seq, ['media' => $media]);

        if ($record !== null) {
            $this->hub->broadcast('message.update', $record);
        }
    }

    private function mediaOf(IncomingMessage $message): ?MediaRef
    {
        return match ($message->type()) {
            Protocol::MSG_IMAGE => $message->image(),
            Protocol::MSG_FILE => $message->file(),
            Protocol::MSG_VIDEO => $message->video(),
            // IncomingMessage 没有 voice()，语音的下载地址在原始帧的 voice 节点里
            Protocol::MSG_VOICE => MediaRef::fromBody(Protocol::MSG_VOICE, $message->raw()['voice'] ?? null),
            default => null,
        };
    }

    /**
     * 完全拿不到文件名时按类型给一个带扩展名的默认名。
     */
    private function defaultFilename(string $type): string
    {
        return match ($type) {
            Protocol::MSG_IMAGE => 'image.jpg',
            Protocol::MSG_VOICE => 'voice.amr',
            Protocol::MSG_VIDEO => 'video.mp4',
            default => 'file.bin',
        };
    }

    private function onEvent(IncomingEvent $event): void
    {
        $record = $this->store->append([
            'id' => $event->id() !== '' ? $event->id() : 'evt-' . bin2hex(random_bytes(6)),
            'kind' => 'event',
            'direction' => 'in',
            'type' => $event->type(),
            'content' => '事件：' . $event->type(),
            'chat_id' => $event->chatId() ?? $event->userId(),
            'chat_type' => $event->chatType() ?? '',
            'user_id' => $event->userId(),
            'req_id' => $event->reqId(),
            'raw' => $event->toArray(),
        ]);

        $this->hub->broadcast('message', $record);
    }

    private function preview(IncomingMessage $message): string
    {
        $content = $message->content();

        if ($content !== '') {
            return $content;
        }

        return match ($message->type()) {
            Protocol::MSG_IMAGE => '[图片]',
            Protocol::MSG_VOICE => '[语音]',
            Protocol::MSG_VIDEO => '[视频]',
            Protocol::MSG_FILE => '[文件] ' . (string) ($message->raw()['file']['filename'] ?? ''),
            Protocol::MSG_MIXED => '[图文混排]',
            default => '[' . $message->type() . ']',
        };
    }

    private function recordOut(string $chatId, string $text, string $mode, bool $ok, ?string $error): void
    {
        ++$this->counters['out'];

        $record = $this->store->append([
            'id' => 'out-' . bin2hex(random_bytes(6)),
            'kind' => 'message',
            'direction' => 'out',
            'type' => $mode === 'reply' ? 'text' : 'markdown',
            'content' => $text,
            'chat_id' => $chatId,
            'chat_type' => 'single',
            'user_id' => '',
            'req_id' => '',
            'mode' => $mode,
            'ok' => $ok,
            'error' => $error,
        ]);

        $this->hub->broadcast('message', $record);
        $this->broadcastStatus();

        if (! $ok) {
            $this->log('error', '发送失败：' . ($error ?? '未知原因'));
        }
    }

    private function fail(Throwable $e): void
    {
        $this->state = 'failed';
        $this->lastError = $e->getMessage();
        ++$this->counters['errors'];
        $this->log('error', $e->getMessage());
        $this->broadcastStatus();
    }

    private function broadcastStatus(): void
    {
        $this->hub->broadcast('status', $this->status());
    }

    private function log(string $level, string $text): void
    {
        $this->hub->log($level, $text);

        // 同步打到终端：页面还没连上时也能看到失败原因
        fwrite(
            $level === 'error' ? STDERR : STDOUT,
            sprintf("[%s][%s] %s\n", date('H:i:s'), $level, $text)
        );
    }

    /**
     * 认证阶段看门狗：超过 15 秒仍停在「连接中」说明握手或回执卡住，
     * 直接给出明确状态，避免界面一直显示连接中。
     */
    private function armWatchdog(): void
    {
        $token = ++$this->watchdogToken;

        $this->timer()->after(15000, function () use ($token): void {
            if ($token !== $this->watchdogToken || $this->state !== 'connecting') {
                return;
            }

            if ($this->bot?->isAuthenticated() === true) {
                return;
            }

            $this->state = 'stalled';
            $this->lastError = '等待订阅认证超过 15 秒，未收到认证回执。';
            $this->log('error', $this->lastError . '请检查网络、ws_url，以及 TLS 证书校验（见 README 排错）。');
            $this->broadcastStatus();
        });
    }

    private function timer(): TimerInterface
    {
        return $this->container->get(TimerInterface::class);
    }
}
