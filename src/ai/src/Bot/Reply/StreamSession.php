<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Reply;

use Larmias\Ai\Bot\Contracts\BotClientInterface;
use Larmias\Ai\Bot\Exceptions\BotException;
use Larmias\Ai\Bot\Message\IncomingEvent;
use Larmias\Ai\Bot\Message\IncomingMessage;
use Larmias\Ai\Bot\Protocol;
use Larmias\Ai\Bot\Support\Text;

use function is_array;
use function microtime;

/**
 * 流式回复会话。
 *
 * 企微流式消息的 content 是全量内容而不是增量，且 10 分钟内必须 finish，
 * 由本类负责累积增量、按字节上限截断并结束流。
 *
 * 会话保留未截断的全量内容，截断只发生在推送的帧上，因此触达上限后继续 push()
 * 不会丢失尾部内容；此时线上帧不再变化，调用方可通过 isTruncated() 感知。
 *
 * 超过 TTL 后服务端不再接受该 stream_id 的推送，此时 push()/update() 会直接抛错，
 * 调用方需要结束会话并重新开启一个新的流。
 */
final class StreamSession
{
    /** 服务端允许的流式消息最长生命周期（秒）。 */
    public const TTL = 600.0;

    /** 未截断的全量内容。 */
    private string $content = '';

    /** 最近一次实际推送的帧内容，用于跳过内容没有变化的重复帧。 */
    private string $sent = '';

    private bool $started = false;

    private bool $finished = false;

    private readonly float $startedAt;

    /**
     * @param array<string, mixed>|IncomingEvent|IncomingMessage $source
     * @param array<int, array<string, mixed>|ImageItem|string> $imageItems
     */
    public function __construct(
        private readonly BotClientInterface $client,
        private readonly array|IncomingEvent|IncomingMessage $source,
        private readonly string $streamId,
        private readonly array $imageItems = [],
        private readonly ?string $feedbackId = null,
        private readonly int $maxBytes = Protocol::MAX_STREAM_BYTES,
    ) {
        $this->startedAt = microtime(true);
    }

    public function id(): string
    {
        return $this->streamId;
    }

    /**
     * 是否已超过服务端规定的流式消息生命周期。
     */
    public function isExpired(float $ttl = self::TTL): bool
    {
        return microtime(true) - $this->startedAt >= $ttl;
    }

    /**
     * 追加增量并推送一次全量内容。
     */
    public function push(string $delta): bool
    {
        return $this->update($this->content . $delta);
    }

    /**
     * 用新的全量内容刷新，线上帧内容没有变化时不会重复推送。
     */
    public function update(string $content): bool
    {
        if ($this->finished) {
            throw new BotException('流式会话已结束，不能继续推送内容。');
        }

        if ($this->isExpired()) {
            throw new BotException('流式会话已超过 10 分钟，请先 finish() 再开启新的流。');
        }

        $payload = Text::limitBytes($content, $this->maxBytes);

        if ($this->started && $payload === $this->sent) {
            // 线上帧没有变化时不必重发，但全量内容仍要累积，否则触顶后的增量会丢失
            $this->content = $content;

            return true;
        }

        $result = $this->client->replyStream(
            $this->source,
            $this->streamId,
            $payload,
            false,
            [],
            $this->started ? null : $this->feedbackId
        );

        if ($result) {
            $this->content = $content;
            $this->sent = $payload;
            $this->started = true;
        }

        return $result;
    }

    /**
     * 结束流式消息，可顺便覆盖最终内容并附带图片。
     *
     * @param array<int, array<string, mixed>|ImageItem|string> $imageItems
     */
    public function finish(?string $content = null, array $imageItems = []): bool
    {
        if ($this->finished) {
            return true;
        }

        $full = $content ?? $this->content;
        $payload = Text::limitBytes($full, $this->maxBytes);
        $items = $imageItems !== [] ? $imageItems : $this->imageItems;

        $result = $this->client->replyStream(
            $this->source,
            $this->streamId,
            $payload,
            true,
            $items,
            $this->started ? null : $this->feedbackId
        );

        if ($result) {
            $this->content = $full;
            $this->sent = $payload;
            $this->finished = true;
        }

        return $result;
    }

    /**
     * 已累积的内容是否超出字节上限（推送的帧会被截断）。
     */
    public function isTruncated(): bool
    {
        return Text::limitBytes($this->content, $this->maxBytes) !== $this->content;
    }

    public function content(): string
    {
        return $this->content;
    }

    public function isStarted(): bool
    {
        return $this->started;
    }

    public function isFinished(): bool
    {
        return $this->finished;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->streamId,
            'content' => $this->content,
            'started' => $this->started,
            'finished' => $this->finished,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rawSource(): array
    {
        if (is_array($this->source)) {
            return $this->source;
        }

        return $this->source->raw();
    }
}
