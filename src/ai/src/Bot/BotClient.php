<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot;

use JsonException;
use Larmias\Ai\Bot\Contracts\BotClientInterface;
use Larmias\Ai\Bot\Contracts\TransportInterface;
use Larmias\Ai\Bot\Exceptions\BotAuthException;
use Larmias\Ai\Bot\Exceptions\BotException;
use Larmias\Ai\Bot\Message\IncomingEvent;
use Larmias\Ai\Bot\Message\IncomingMessage;
use Larmias\Ai\Bot\Message\MediaRef;
use Larmias\Ai\Bot\Reply\ImageItem;
use Larmias\Ai\Bot\Reply\StreamSession;
use Larmias\Ai\Bot\Reply\TemplateCard;
use Larmias\Ai\Bot\Support\Emitter;
use Larmias\Ai\Bot\Support\FileDownloader;
use Larmias\Ai\Bot\Support\MediaUploader;
use Larmias\Ai\Bot\Support\RequestId;
use Larmias\Ai\Bot\Support\Text;
use Larmias\Client\Runtime;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\TimerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use function array_filter;
use function array_merge;
use function array_shift;
use function array_splice;
use function array_values;
use function basename;
use function count;
use function file_get_contents;
use function in_array;
use function is_array;
use function is_file;
use function is_string;
use function json_decode;
use function json_encode;
use function microtime;
use function min;
use function sprintf;
use function str_starts_with;
use function usleep;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * 企业微信智能机器人客户端（WebSocket 长连接）。
 *
 * 负责订阅认证、心跳保活、断线重连、回调分发与串行回复队列；
 * 消息体解析、模板卡片、素材上传与文件解密分别由伴随类型承担。
 */
class BotClient implements BotClientInterface
{
    /**
     * 默认连接参数。
     *
     * heartbeat / reconnect 单位均为毫秒，timeout 单位为秒。
     */
    public const DEFAULT_OPTIONS = [
        'bot_id' => '',
        'secret' => '',
        'ws_url' => Protocol::WS_URL,
        'heartbeat_interval' => 30000,
        'heartbeat_miss_limit' => 2,
        'reconnect_interval' => 1000,
        'reconnect_max_delay' => 30000,
        'max_reconnect_attempts' => 10,
        'request_timeout' => 10.0,
        'ack_timeout' => 5.0,
        'poll_interval' => 1.0,
        'max_expired_replies' => 1024,
        'max_reply_queue' => Protocol::MAX_REPLY_QUEUE,
        'max_stream_bytes' => Protocol::MAX_STREAM_BYTES,
        'download' => self::DEFAULT_DOWNLOAD,
    ];

    public const DEFAULT_DOWNLOAD = [
        'max_bytes' => FileDownloader::DEFAULT_MAX_BYTES,
        'allowed_hosts' => [],
    ];

    /** @var array<string, mixed> */
    private array $options;

    private Emitter $emitter;

    private bool $running = false;

    private bool $authenticated = false;

    private bool $authenticating = false;

    private bool $kicked = false;

    private int $reconnectAttempts = 0;

    private int $missedPings = 0;

    private float $lastPingAt = 0.0;

    /** @var array<string, bool> 正在等待回执的 req_id */
    private array $inflight = [];

    /** @var array<string, float> */
    private array $inflightAt = [];

    /** @var array<string, true> 等待迟到回执，避免误确认同一请求的新回复。 */
    private array $expiredReplies = [];

    /** @var array<string, array<int, array<string, mixed>>> 同一 req_id 的待发送队列 */
    private array $queues = [];

    /** @var array<string, array<string, mixed>> */
    private array $acks = [];

    /** @var array<string, bool> */
    private array $waiting = [];

    /** @var list<array<string, mixed>> */
    private array $authPendingFrames = [];

    private ?MediaUploader $uploader = null;

    private ?FileDownloader $downloader = null;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        array $options,
        private readonly TransportInterface $transport,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?CoroutineInterface $coroutine = null,
        private readonly ?TimerInterface $timer = null,
    ) {
        $options['download'] = array_merge(
            self::DEFAULT_DOWNLOAD,
            is_array($options['download'] ?? null) ? $options['download'] : []
        );
        $this->options = array_merge(self::DEFAULT_OPTIONS, $options);
        $this->emitter = new Emitter();

        if ((string) $this->options['bot_id'] === '' || (string) $this->options['secret'] === '') {
            throw new BotException('缺少智能机器人配置：bot_id 与 secret 均为必填。');
        }
    }

    public function getBotId(): string
    {
        return (string) $this->options['bot_id'];
    }

    /**
     * @param array<int, string>|string $events
     */
    public function on(array|string $events, callable $listener): static
    {
        $this->emitter->on($events, $listener);

        return $this;
    }

    public function off(string $event, ?callable $listener = null): static
    {
        $this->emitter->off($event, $listener);

        return $this;
    }

    public function connect(): void
    {
        if ($this->transport->isConnected() && $this->authenticated) {
            return;
        }

        // 认证期间再次连接会打断正在等待的订阅回执，必须直接拒绝
        $this->assertNotAuthenticating();

        $this->kicked = false;
        $this->reconnectAttempts = 0;

        $this->clearConnectionState();
        if (! $this->transport->connect()) {
            throw new BotException('无法建立 WebSocket 连接。');
        }

        try {
            $this->authenticate();
        } catch (Throwable $e) {
            $this->authenticated = false;
            $this->transport->close();
            throw $e;
        }
    }

    public function start(): void
    {
        if ($this->running) {
            return;
        }

        if ($this->coroutine === null) {
            throw new BotException('当前环境没有协程运行时，请改用 run() 阻塞运行。');
        }

        $this->running = true;

        try {
            $this->coroutine->create(function (): void {
                if (! $this->running) {
                    return;
                }
                try {
                    $this->connect();
                    $this->loop();
                } catch (Throwable $e) {
                    $this->running = false;
                    $this->transport->close();
                    $this->fail($e);
                }
            });
        } catch (Throwable $e) {
            $this->running = false;
            throw $e;
        }
    }

    public function run(?float $pollInterval = null): void
    {
        if ($this->running) {
            return;
        }

        $this->assertCanWait();

        $this->running = true;

        try {
            $this->connect();
        } catch (Throwable $e) {
            $this->running = false;
            throw $e;
        }

        $this->loop($pollInterval);
    }

    public function pump(?float $timeout = null): void
    {
        $this->assertNotAuthenticating();
        $frame = $this->read($timeout ?? 0.0);

        if ($frame !== null) {
            $this->handleFrame($frame);
        } elseif (! $this->transport->isConnected()) {
            throw new BotException('WebSocket 连接已断开。');
        }

        // 收到下行帧时也要保活并回收超时回执，否则高频回调会让心跳与队列永久停摆
        $this->heartbeat();
        $this->expireReplies();
    }

    public function disconnect(): void
    {
        $this->running = false;
        $this->clearConnectionState();
        $this->transport->close();
        $this->emit('disconnected', 'manual');
    }

    public function isConnected(): bool
    {
        return $this->transport->isConnected();
    }

    public function isAuthenticated(): bool
    {
        return $this->authenticated;
    }

    public function command(string $cmd, ?array $body = null, ?float $timeout = null): array
    {
        $this->assertCanWait();
        $this->ensureReady();

        $reqId = RequestId::generate($cmd);
        $frame = ['cmd' => $cmd, 'headers' => ['req_id' => $reqId]];

        if ($body !== null) {
            $frame['body'] = $body;
        }

        // 先登记等待状态，避免同步传输在 send() 内触发接收循环时丢失回执。
        $this->waiting[$reqId] = true;
        try {
            $this->writeFrameNow($frame);
        } catch (Throwable $e) {
            unset($this->waiting[$reqId], $this->acks[$reqId]);
            throw $e;
        }

        return $this->waitForAck($reqId, $timeout);
    }

    public function replyMessage(array|IncomingEvent|IncomingMessage $source, array $body, ?string $cmd = null): bool
    {
        $reqId = $this->sourceReqId($source);

        if ($reqId === '') {
            throw new BotException('无效的回调帧，缺少 headers.req_id。');
        }

        return $this->write([
            'cmd' => $cmd ?? Protocol::CMD_RESPOND_MSG,
            'headers' => ['req_id' => $reqId],
            'body' => $body,
        ]);
    }

    public function replyStream(
        array|IncomingEvent|IncomingMessage $source,
        string $streamId,
        string $content,
        bool $finish = false,
        array $imageItems = [],
        ?string $feedbackId = null,
    ): bool {
        $stream = [
            'id' => $streamId,
            'finish' => $finish,
            'content' => Text::limitBytes($content, (int) $this->options['max_stream_bytes']),
        ];

        $items = $this->imageItems($imageItems);
        if ($finish && $items !== []) {
            $stream['msg_item'] = $items;
        }

        if ($feedbackId !== null) {
            $stream['feedback'] = ['id' => $feedbackId];
        }

        return $this->replyMessage($source, ['msgtype' => Protocol::REPLY_STREAM, 'stream' => $stream]);
    }

    /**
     * @param array<string, mixed>|IncomingEvent|IncomingMessage $source
     */
    public function stream(array|IncomingEvent|IncomingMessage $source, ?string $streamId = null): StreamSession
    {
        return new StreamSession(
            $this,
            $source,
            $streamId ?? RequestId::generate(Protocol::REPLY_STREAM),
            [],
            null,
            (int) $this->options['max_stream_bytes'],
        );
    }

    /**
     * @param array<string, mixed>|IncomingEvent|IncomingMessage $source
     * @param array<string, mixed>|string|TemplateCard $content
     */
    public function replyWelcome(array|IncomingEvent|IncomingMessage $source, array|string|TemplateCard $content): bool
    {
        if (is_string($content)) {
            $body = ['msgtype' => Protocol::MSG_TEXT, 'text' => ['content' => $content]];
        } else {
            $body = [
                'msgtype' => Protocol::REPLY_TEMPLATE_CARD,
                'template_card' => $this->cardArray($content),
            ];
        }

        return $this->replyMessage($source, $body, Protocol::CMD_RESPOND_WELCOME);
    }

    /**
     * @param array<string, mixed>|IncomingEvent|IncomingMessage $source
     * @param array<string, mixed>|TemplateCard $card
     */
    public function replyTemplateCard(
        array|IncomingEvent|IncomingMessage $source,
        array|TemplateCard $card,
        ?string $feedbackId = null,
    ): bool {
        $data = $this->cardArray($card);

        if ($feedbackId !== null) {
            $data['feedback'] = ['id' => $feedbackId];
        }

        return $this->replyMessage($source, [
            'msgtype' => Protocol::REPLY_TEMPLATE_CARD,
            'template_card' => $data,
        ]);
    }

    /**
     * @param array<string, mixed>|IncomingEvent|IncomingMessage $source
     * @param array<string, mixed> $options
     */
    public function replyStreamWithCard(
        array|IncomingEvent|IncomingMessage $source,
        string $streamId,
        string $content,
        bool $finish = false,
        array $options = [],
    ): bool {
        $stream = [
            'id' => $streamId,
            'finish' => $finish,
            'content' => Text::limitBytes($content, (int) $this->options['max_stream_bytes']),
        ];

        $items = $this->imageItems(is_array($options['image_items'] ?? null) ? $options['image_items'] : []);
        if ($finish && $items !== []) {
            $stream['msg_item'] = $items;
        }

        if (is_string($options['feedback'] ?? null)) {
            $stream['feedback'] = ['id' => $options['feedback']];
        }

        $body = ['msgtype' => Protocol::REPLY_STREAM_CARD, 'stream' => $stream];

        if (isset($options['card'])) {
            $card = $options['card'];

            if (! is_array($card) && ! $card instanceof TemplateCard) {
                throw new BotException('options.card 必须是数组或 TemplateCard 实例。');
            }

            $card = $this->cardArray($card);
            if (is_string($options['card_feedback'] ?? null)) {
                $card['feedback'] = ['id' => $options['card_feedback']];
            }
            $body['template_card'] = $card;
        }

        return $this->replyMessage($source, $body);
    }

    /**
     * @param array<string, mixed>|IncomingEvent|IncomingMessage $source
     * @param array<string, mixed>|TemplateCard $card
     * @param array<int, string> $userids
     */
    public function updateTemplateCard(
        array|IncomingEvent|IncomingMessage $source,
        array|TemplateCard $card,
        array $userids = [],
    ): bool {
        $body = [
            'response_type' => 'update_template_card',
            'template_card' => $this->cardArray($card),
        ];

        if ($userids !== []) {
            $body['userids'] = array_values($userids);
        }

        return $this->replyMessage($source, $body, Protocol::CMD_RESPOND_UPDATE);
    }

    public function sendMessage(string $chatId, array|TemplateCard $body): bool
    {
        $payload = $body instanceof TemplateCard
            ? ['msgtype' => Protocol::REPLY_TEMPLATE_CARD, 'template_card' => $body->toArray()]
            : $body;

        $payload['chatid'] = $chatId;
        $this->command(Protocol::CMD_SEND_MSG, $payload);

        return true;
    }

    /**
     * @param array<string, mixed>|IncomingEvent|IncomingMessage $source
     * @param array<string, string> $video
     */
    public function replyMedia(
        array|IncomingEvent|IncomingMessage $source,
        string $type,
        string $mediaId,
        array $video = [],
    ): bool {
        return $this->replyMessage($source, $this->mediaBody($type, $mediaId, $video));
    }

    public function sendMediaMessage(string $chatId, string $type, string $mediaId, array $video = []): bool
    {
        $body = $this->mediaBody($type, $mediaId, $video);
        $body['chatid'] = $chatId;
        $this->command(Protocol::CMD_SEND_MSG, $body);

        return true;
    }

    public function uploadMedia(string $content, string $type, string $filename): array
    {
        return $this->uploader()->upload($content, $type, $filename);
    }

    public function uploadMediaFile(string $path, string $type = Protocol::MSG_FILE, ?string $filename = null): array
    {
        if (! is_file($path)) {
            throw new BotException('文件不存在: ' . $path);
        }

        $content = file_get_contents($path);

        if ($content === false) {
            throw new BotException('文件读取失败: ' . $path);
        }

        return $this->uploadMedia($content, $type, $filename ?? basename($path));
    }

    public function downloadFile(string $url, ?string $aesKey = null): array
    {
        return $this->downloader()->download($url, $aesKey);
    }

    public function download(MediaRef $media): array
    {
        return $this->downloadFile($media->url(), $media->aesKey());
    }

    public function hasPendingReply(array|IncomingEvent|IncomingMessage $source): bool
    {
        $reqId = $this->sourceReqId($source);

        return $reqId !== '' && isset($this->inflight[$reqId]);
    }

    /**
     * 接收循环。
     */
    protected function loop(?float $pollInterval = null): void
    {
        $poll = $pollInterval ?? (float) $this->options['poll_interval'];

        while ($this->running) {
            try {
                $this->pump($poll);
            } catch (Throwable $e) {
                // 监听器中可能调用了 disconnect()
                if (! $this->isRunning()) {
                    break;
                }

                $this->fail($e);

                if (! $this->reconnect()) {
                    break;
                }
            }
        }

        $this->running = false;
        $this->authenticated = false;

        if ($this->transport->isConnected()) {
            $this->transport->close();
        }
    }

    protected function isRunning(): bool
    {
        return $this->running;
    }

    /**
     * 订阅认证，认证失败（errcode != 0）视为不可恢复错误。
     */
    protected function authenticate(): void
    {
        $this->authenticating = true;

        try {
            $this->emit('connected');
            $this->waitForAuth();
        } catch (Throwable $e) {
            $this->authPendingFrames = [];
            throw $e;
        } finally {
            $this->authenticating = false;
        }

        $this->emit('authenticated');
        while ($this->authPendingFrames !== [] && $this->authenticated && $this->transport->isConnected()) {
            $this->handleFrame(array_shift($this->authPendingFrames));
        }
    }

    protected function waitForAuth(): void
    {
        $timeout = (float) $this->options['request_timeout'];
        $deadline = microtime(true) + $timeout;
        $reqId = RequestId::generate(Protocol::CMD_SUBSCRIBE);

        $this->writeFrameNow([
            'cmd' => Protocol::CMD_SUBSCRIBE,
            'headers' => ['req_id' => $reqId],
            'body' => [
                'bot_id' => (string) $this->options['bot_id'],
                'secret' => (string) $this->options['secret'],
            ],
        ]);

        while (microtime(true) < $deadline) {
            $frame = $this->read(0.5);

            if ($frame === null) {
                if (! $this->transport->isConnected()) {
                    throw new BotException('连接在认证完成前关闭。');
                }

                continue;
            }

            if ($this->frameReqId($frame) === $reqId && ! isset($frame['cmd'])) {
                $errcode = (int) ($frame['errcode'] ?? 0);

                if ($errcode !== 0) {
                    throw new BotAuthException(sprintf(
                        '智能机器人认证失败: %s (code: %d)',
                        $this->errmsg($frame),
                        $errcode
                    ));
                }

                $this->authenticated = true;
                $this->missedPings = 0;
                $this->lastPingAt = microtime(true);
                return;
            }

            if (in_array($frame['cmd'] ?? null, [Protocol::CMD_MSG_CALLBACK, Protocol::CMD_EVENT_CALLBACK], true)) {
                $this->authPendingFrames[] = $frame;
            } else {
                $this->handleFrame($frame);
            }
        }

        throw new BotException('等待订阅认证响应超时。');
    }

    /**
     * @param array<string, mixed> $frame
     */
    protected function handleFrame(array $frame): void
    {
        $cmd = is_string($frame['cmd'] ?? null) ? $frame['cmd'] : '';
        $reqId = $this->frameReqId($frame);

        if ($cmd === Protocol::CMD_MSG_CALLBACK) {
            $this->dispatchMessage($frame);

            return;
        }

        if ($cmd === Protocol::CMD_EVENT_CALLBACK) {
            $this->dispatchEvent($frame);

            return;
        }

        // 回执帧没有 cmd，只带 req_id 与 errcode
        if ($cmd === '' && $reqId !== '') {
            $this->handleAck($reqId, $frame);

            return;
        }

        $this->logger?->debug('收到未知帧: ' . $this->encode($frame));
    }

    /**
     * @param array<string, mixed> $frame
     */
    protected function dispatchMessage(array $frame): void
    {
        $message = IncomingMessage::fromFrame($frame);

        if ($message === null) {
            $this->logger?->warning('忽略无效的消息回调: ' . $this->encode($frame));

            return;
        }

        $this->emit('message', $message, $frame);
        $this->emit('message.' . $message->type(), $message, $frame);
    }

    /**
     * @param array<string, mixed> $frame
     */
    protected function dispatchEvent(array $frame): void
    {
        $event = IncomingEvent::fromFrame($frame);

        if ($event === null) {
            $this->logger?->warning('忽略无效的事件回调: ' . $this->encode($frame));

            return;
        }

        // 有新连接完成订阅时会推送该事件并断开当前连接，此时不再自动重连，避免互相踢下线
        if ($event->is(Protocol::EVENT_DISCONNECTED)) {
            $this->kicked = true;
        }

        $this->emit('event', $event, $frame);
        $this->emit('event.' . $event->type(), $event, $frame);
    }

    /**
     * @param array<string, mixed> $frame
     */
    protected function handleAck(string $reqId, array $frame): void
    {
        $errcode = (int) ($frame['errcode'] ?? 0);

        if (isset($this->waiting[$reqId])) {
            $this->acks[$reqId] = $frame;
            return;
        }

        if (str_starts_with($reqId, Protocol::CMD_PING . '_')) {
            if ($errcode === 0) {
                $this->missedPings = 0;
            } else {
                $this->logger?->warning(sprintf('心跳回执异常: %s (code: %d)', $this->errmsg($frame), $errcode));
            }

            return;
        }

        if (isset($this->expiredReplies[$reqId])) {
            unset($this->expiredReplies[$reqId]);
            return;
        }

        unset($this->inflight[$reqId], $this->inflightAt[$reqId]);

        if ($errcode !== 0) {
            $this->logger?->warning(sprintf(
                '命令回执错误: req_id=%s, %s (code: %d)',
                $reqId,
                $this->errmsg($frame),
                $errcode
            ));
        }

        $this->flushQueue($reqId);
    }

    /**
     * 发送一个帧。serial 为 true 时同一 req_id 串行发送，等回执后再发下一条。
     *
     * @param array<string, mixed> $frame
     */
    protected function write(array $frame, bool $serial = true): bool
    {
        $reqId = $this->frameReqId($frame);

        if ($serial && isset($this->expiredReplies[$reqId])) {
            return false;
        }

        if ($serial && $reqId !== '' && (isset($this->inflight[$reqId]) || ! empty($this->queues[$reqId]))) {
            $queue = $this->queues[$reqId] ?? [];

            if (count($queue) >= (int) $this->options['max_reply_queue'] && ! $this->makeRoom($reqId, $queue, $frame)) {
                return false;
            }

            $queue[] = $frame;
            $this->queues[$reqId] = $queue;

            return true;
        }

        $this->writeFrameNow($frame, $serial);

        return true;
    }

    /**
     * 队列已满时腾出一个位置：流式帧携带的是全量内容，较早的未完成帧可以被新帧取代；
     * 其它消息彼此独立，只能丢弃当前这条。结束帧永远不会被淘汰。
     *
     * @param array<int, array<string, mixed>> $queue
     * @param array<string, mixed> $frame
     */
    protected function makeRoom(string $reqId, array &$queue, array $frame): bool
    {
        $stale = null;

        if ($this->isStreamFrame($frame)) {
            foreach ($queue as $index => $queued) {
                if ($this->isStreamFrame($queued) && ! $this->isStreamFinish($queued)) {
                    $stale = $index;
                    break;
                }
            }
        }

        if ($stale === null) {
            $this->logger?->warning(sprintf(
                'req_id=%s 的回复队列已满(%d)，丢弃当前消息。',
                $reqId,
                (int) $this->options['max_reply_queue']
            ));

            return false;
        }

        array_splice($queue, $stale, 1);

        return true;
    }

    /**
     * @param array<string, mixed> $frame
     */
    protected function isStreamFrame(array $frame): bool
    {
        return in_array($frame['body']['msgtype'] ?? null, [Protocol::REPLY_STREAM, Protocol::REPLY_STREAM_CARD], true);
    }

    /**
     * @param array<string, mixed> $frame
     */
    protected function isStreamFinish(array $frame): bool
    {
        return (bool) ($frame['body']['stream']['finish'] ?? false);
    }

    /**
     * @param array<string, mixed> $frame
     */
    protected function writeFrameNow(array $frame, bool $serial = false): void
    {
        $reqId = $this->frameReqId($frame);

        try {
            $payload = json_encode(
                $frame,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
            );
        } catch (JsonException $e) {
            throw new BotException('消息序列化失败: ' . $e->getMessage(), 0, $e);
        }

        if ($serial && $reqId !== '') {
            $this->inflight[$reqId] = true;
            $this->inflightAt[$reqId] = microtime(true);
        }

        try {
            if (! $this->transport->send($payload)) {
                throw new BotException('消息发送失败，连接可能已断开。');
            }
        } catch (Throwable $e) {
            unset($this->inflight[$reqId], $this->inflightAt[$reqId]);
            throw $e;
        }
    }

    /**
     * 等待命令回执，期间继续处理其它回调。
     *
     * @return array<string, mixed>
     */
    protected function waitForAck(string $reqId, ?float $timeout = null): array
    {
        $timeout ??= (float) $this->options['request_timeout'];
        $deadline = microtime(true) + $timeout;

        try {
            while (true) {
                if (isset($this->acks[$reqId])) {
                    $frame = $this->acks[$reqId];
                    unset($this->acks[$reqId]);

                    $errcode = (int) ($frame['errcode'] ?? 0);
                    if ($errcode !== 0) {
                        throw new BotException(sprintf('命令执行失败: %s (code: %d)', $this->errmsg($frame), $errcode));
                    }

                    return $frame;
                }

                $remaining = $deadline - microtime(true);

                if ($remaining <= 0) {
                    throw new BotException(sprintf('等待命令回执超时(%ss)。', $timeout));
                }

                $frame = $this->read(min($remaining, 0.5));

                if ($frame !== null) {
                    $this->handleFrame($frame);
                }

                if (! $this->transport->isConnected()) {
                    throw new BotException('等待命令回执时连接断开。');
                }

                // 等待回执期间同样要保活并回收超时回执，否则长时间命令会让心跳与队列停摆
                $this->heartbeat();
                $this->expireReplies();
            }
        } finally {
            unset($this->waiting[$reqId], $this->acks[$reqId]);
        }
    }

    /**
     * 有心跳到期时发送 ping，连续未收到回执则判定连接失效。
     */
    protected function heartbeat(): void
    {
        $interval = (int) $this->options['heartbeat_interval'] / 1000;
        $now = microtime(true);

        if ($now - $this->lastPingAt < $interval) {
            return;
        }

        if ($this->missedPings >= (int) $this->options['heartbeat_miss_limit']) {
            throw new BotException(sprintf('连续 %d 次心跳未收到回执，判定连接不可用。', $this->missedPings));
        }

        ++$this->missedPings;
        $this->lastPingAt = $now;
        $this->writeFrameNow([
            'cmd' => Protocol::CMD_PING,
            'headers' => ['req_id' => RequestId::generate(Protocol::CMD_PING)],
        ]);
    }

    /**
     * 回执超时的回复不再阻塞队列。
     */
    protected function expireReplies(): void
    {
        $ackTimeout = (float) $this->options['ack_timeout'];

        if ($ackTimeout <= 0 || $this->inflightAt === []) {
            return;
        }

        $deadline = microtime(true) - $ackTimeout;

        foreach ($this->inflightAt as $reqId => $at) {
            if ($at > $deadline) {
                continue;
            }

            $reqId = (string) $reqId;
            unset($this->inflight[$reqId], $this->inflightAt[$reqId], $this->queues[$reqId]);

            // 同一 req_id 的回执没有序号，只能在旧连接关闭后安全地忘记超时记录。
            if (count($this->expiredReplies) >= max(1, (int) $this->options['max_expired_replies'])) {
                $this->transport->close();
                $this->clearConnectionState();
                throw new BotException('超时回复记录已达上限，已关闭连接以隔离迟到回执。');
            }
            $this->expiredReplies[$reqId] = true;
            $error = new BotException(sprintf('回复回执超时，取消该请求的待发送回复: %s', $reqId));
            $this->logger?->warning($error->getMessage());
            $this->emit('error', $error);
        }
    }

    protected function flushQueue(string $reqId): void
    {
        $queue = $this->queues[$reqId] ?? [];

        if ($queue === []) {
            unset($this->queues[$reqId]);

            return;
        }

        $next = array_shift($queue);

        if ($queue === []) {
            unset($this->queues[$reqId]);
        } else {
            $this->queues[$reqId] = $queue;
        }

        $this->writeFrameNow($next, true);
    }

    /**
     * 指数退避重连，认证失败或被踢下线时不再重试。
     */
    protected function reconnect(): bool
    {
        if ($this->kicked) {
            $this->logger?->warning('连接已被新连接踢下线，停止自动重连。');
            $this->emit('error', new BotException('连接已被新连接踢下线，停止自动重连。'));

            return false;
        }

        $max = (int) $this->options['max_reconnect_attempts'];

        while ($this->running) {
            $attempt = ++$this->reconnectAttempts;

            if ($max !== -1 && $attempt > $max) {
                $this->logger?->error(sprintf('重连次数已达上限(%d)，停止重连。', $max));
                $this->emit('error', new BotException('重连次数已达上限。'));

                return false;
            }

            $this->emit('reconnecting', $attempt);
            $this->sleep($this->backoff($attempt));

            if (! $this->running) {
                return false;
            }

            try {
                $this->transport->close();
                $this->clearConnectionState();
                if (! $this->transport->connect()) {
                    throw new BotException('无法建立 WebSocket 连接。');
                }
                $this->authenticate();
                $this->reconnectAttempts = 0;

                return true;
            } catch (BotAuthException $e) {
                $this->fail($e);

                return false;
            } catch (Throwable $e) {
                $this->fail($e);
            }
        }

        return false;
    }

    protected function fail(Throwable $e): void
    {
        $this->authenticated = false;
        $this->logger?->error('智能机器人连接异常: ' . $e->getMessage());
        $this->emit('error', $e);
        $this->emit('disconnected', $e->getMessage());
    }

    protected function ensureReady(): void
    {
        $this->assertNotAuthenticating();

        if ($this->transport->isConnected() && $this->authenticated) {
            return;
        }

        // 被新连接踢下线后不能再自动重连，否则两条连接会互相踢下线
        if ($this->kicked) {
            throw new BotException('连接已被新连接踢下线，不再自动重连。');
        }

        $this->connect();
    }

    /**
     * 认证过程中不能再发起新的连接或命令，否则会抢走正在等待的订阅回执。
     */
    protected function assertNotAuthenticating(): void
    {
        if ($this->authenticating) {
            throw new BotException('订阅认证进行中，请等待认证完成后再操作。');
        }
    }

    /**
     * 异步传输的 receive() 靠事件循环推送，没有协程就无法让出执行权，等待回执只会空转到超时。
     */
    protected function assertCanWait(): void
    {
        if ($this->transport->isAsync() && ! Runtime::isCo()) {
            throw new BotException('传输处于异步模式，等待回执必须在协程中调用，请改用 start() 或关闭 transport.async。');
        }
    }

    /**
     * @return null|array<string, mixed>
     */
    protected function read(?float $timeout): ?array
    {
        if ($this->authenticated && ! $this->authenticating && $this->authPendingFrames !== []) {
            return array_shift($this->authPendingFrames);
        }
        $payload = $this->transport->receive($timeout);

        if ($payload === null) {
            return null;
        }

        try {
            $frame = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->logger?->warning('无法解析收到的帧: ' . $e->getMessage());

            return null;
        }

        return is_array($frame) ? $frame : null;
    }

    protected function emit(string $event, mixed ...$args): void
    {
        foreach ($this->emitter->emit($event, ...$args) as $error) {
            $this->logger?->error('事件监听器执行失败: ' . $error->getMessage());

            if ($event === 'error') {
                continue;
            }

            foreach ($this->emitter->emit('error', $error) as $nested) {
                $this->logger?->error('错误事件监听器执行失败: ' . $nested->getMessage());
            }
        }
    }

    protected function sleep(float $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }

        if ($this->timer !== null && $this->coroutine !== null && $this->coroutine->isCoroutine()) {
            $this->timer->sleep($seconds);

            return;
        }

        usleep((int) ($seconds * 1000000));
    }

    protected function backoff(int $attempt): float
    {
        $base = (int) $this->options['reconnect_interval'] / 1000;
        $maxDelay = (int) $this->options['reconnect_max_delay'] / 1000;

        return min($base * (2 ** ($attempt - 1)), $maxDelay);
    }

    /**
     * @param array<string, mixed> $frame
     */
    protected function frameReqId(array $frame): string
    {
        $headers = $frame['headers'] ?? null;

        return is_array($headers) && is_string($headers['req_id'] ?? null) ? $headers['req_id'] : '';
    }

    /**
     * @param array<string, mixed>|IncomingEvent|IncomingMessage $source
     */
    protected function sourceReqId(array|IncomingEvent|IncomingMessage $source): string
    {
        return is_array($source) ? $this->frameReqId($source) : $source->reqId();
    }

    /**
     * @param array<string, mixed>|TemplateCard $card
     * @return array<string, mixed>
     */
    protected function cardArray(array|TemplateCard $card): array
    {
        return $card instanceof TemplateCard ? $card->toArray() : $card;
    }

    /**
     * @param array<int, array<string, mixed>|ImageItem|string> $items
     * @return array<int, array<string, mixed>>
     */
    protected function imageItems(array $items): array
    {
        $result = [];

        foreach ($items as $item) {
            $normalized = ImageItem::normalize($item);

            if ($normalized !== null) {
                $result[] = $normalized;
            }
        }

        return $result;
    }

    /**
     * @param array<string, string> $video
     * @return array<string, mixed>
     */
    protected function mediaBody(string $type, string $mediaId, array $video = []): array
    {
        if (! Protocol::isMediaType($type)) {
            throw new BotException('不支持的媒体类型: ' . $type);
        }

        if ($mediaId === '') {
            throw new BotException('media_id 不能为空，请先上传临时素材。');
        }

        if ($type === Protocol::MSG_VIDEO && $video !== []) {
            $media = ['media_id' => $mediaId];

            if (isset($video['title'])) {
                $media['title'] = $video['title'];
            }

            if (isset($video['description'])) {
                $media['description'] = $video['description'];
            }

            return ['msgtype' => $type, 'video' => $media];
        }

        return ['msgtype' => $type, $type => ['media_id' => $mediaId]];
    }

    /**
     * @param array<string, mixed> $frame
     */
    protected function errmsg(array $frame): string
    {
        $errmsg = $frame['errmsg'] ?? null;

        return is_string($errmsg) ? $errmsg : '';
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }

    protected function uploader(): MediaUploader
    {
        return $this->uploader ??= new MediaUploader(
            $this,
            $this->logger,
            timer: $this->timer,
            coroutine: $this->coroutine,
        );
    }

    protected function downloader(): FileDownloader
    {
        if ($this->downloader === null) {
            $download = is_array($this->options['download'] ?? null) ? $this->options['download'] : [];
            $allowedHosts = is_array($download['allowed_hosts'] ?? null) ? $download['allowed_hosts'] : [];

            $this->downloader = new FileDownloader(
                maxBytes: (int) ($download['max_bytes'] ?? FileDownloader::DEFAULT_MAX_BYTES),
                allowedHosts: array_values(array_filter($allowedHosts, 'is_string')),
            );
        }

        return $this->downloader;
    }

    private function clearConnectionState(): void
    {
        $this->authenticated = false;
        $this->authPendingFrames = [];
        $this->inflight = [];
        $this->inflightAt = [];
        $this->queues = [];
        $this->expiredReplies = [];
        $this->acks = [];
        $this->waiting = [];
    }
}
