<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Message;

use Larmias\Ai\Bot\Protocol;

use function explode;
use function is_array;
use function is_int;
use function is_string;

/**
 * 收到的用户消息（aibot_msg_callback）。
 *
 * 支持 text / image / mixed / voice / file / video 六种类型，
 * 同时保留原始数组，便于访问协议后续新增字段。
 */
final class IncomingMessage
{
    /**
     * @param array<string, mixed> $body
     */
    public function __construct(
        private readonly array $body,
        private readonly string $reqId = '',
    ) {
    }

    /**
     * 从完整帧解析，缺少 msgtype 时返回 null。
     *
     * @param array<string, mixed> $frame
     */
    public static function fromFrame(array $frame): ?self
    {
        $body = $frame['body'] ?? null;

        if (! is_array($body) || ! is_string($body['msgtype'] ?? null)) {
            return null;
        }

        return new self($body, self::headerReqId($frame));
    }

    /**
     * @param array<string, mixed> $frame
     */
    public static function headerReqId(array $frame): string
    {
        $headers = $frame['headers'] ?? null;

        return is_array($headers) && is_string($headers['req_id'] ?? null) ? $headers['req_id'] : '';
    }

    public function id(): string
    {
        return $this->string('msgid');
    }

    public function type(): string
    {
        return $this->string('msgtype');
    }

    public function botId(): string
    {
        return $this->string('aibotid');
    }

    public function chatId(): ?string
    {
        $chatId = $this->body['chatid'] ?? null;

        return is_string($chatId) && $chatId !== '' ? $chatId : null;
    }

    public function chatType(): ?string
    {
        $type = $this->body['chattype'] ?? null;

        return is_string($type) && $type !== '' ? $type : null;
    }

    public function isGroup(): bool
    {
        return $this->chatType() === Protocol::CHAT_GROUP;
    }

    public function isSingle(): bool
    {
        return $this->chatType() === Protocol::CHAT_SINGLE;
    }

    public function userId(): string
    {
        $from = $this->body['from'] ?? null;

        return is_array($from) ? self::value($from, 'userid') : '';
    }

    public function corpId(): ?string
    {
        $from = $this->body['from'] ?? null;
        $corpId = is_array($from) ? ($from['corpid'] ?? null) : null;

        return is_string($corpId) && $corpId !== '' ? $corpId : null;
    }

    /**
     * 可读文本内容：文本消息取正文，语音取识别结果，图文混排拼接文本项。
     */
    public function content(): string
    {
        return match ($this->type()) {
            Protocol::MSG_TEXT => $this->string('text.content', nested: true),
            Protocol::MSG_VOICE => $this->string('voice.content', nested: true),
            Protocol::MSG_MIXED => (string) $this->mixed()?->text(),
            default => '',
        };
    }

    public function text(): ?string
    {
        return $this->type() === Protocol::MSG_TEXT ? $this->string('text.content', nested: true) : null;
    }

    public function voiceText(): ?string
    {
        return $this->type() === Protocol::MSG_VOICE ? $this->string('voice.content', nested: true) : null;
    }

    public function image(): ?MediaRef
    {
        return MediaRef::fromBody(Protocol::MSG_IMAGE, $this->body['image'] ?? null);
    }

    public function file(): ?MediaRef
    {
        return MediaRef::fromBody(Protocol::MSG_FILE, $this->body['file'] ?? null);
    }

    public function video(): ?MediaRef
    {
        return MediaRef::fromBody(Protocol::MSG_VIDEO, $this->body['video'] ?? null);
    }

    public function mixed(): ?MixedContent
    {
        $mixed = $this->body['mixed'] ?? null;

        return is_array($mixed) ? new MixedContent($mixed) : null;
    }

    public function quote(): ?QuoteRef
    {
        $quote = $this->body['quote'] ?? null;

        return is_array($quote) ? new QuoteRef($quote) : null;
    }

    public function responseUrl(): ?string
    {
        $url = $this->body['response_url'] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }

    public function createdAt(): ?int
    {
        $time = $this->body['create_time'] ?? null;

        return is_int($time) ? $time : null;
    }

    /**
     * 回调来源：ai_assistant（智能助理调用）/ channel（频道），普通用户消息返回 null。
     */
    public function compatSource(): ?string
    {
        $compat = $this->body['compat_info'] ?? null;
        $source = is_array($compat) ? ($compat['source'] ?? null) : null;

        return is_string($source) && $source !== '' ? $source : null;
    }

    public function reqId(): string
    {
        return $this->reqId;
    }

    /**
     * @return array<string, mixed>
     */
    public function raw(): array
    {
        return $this->body;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->body;
    }

    /**
     * 支持 a.b 形式的取值。
     */
    private function string(string $key, bool $nested = false): string
    {
        if (! $nested) {
            return self::value($this->body, $key);
        }

        [$first, $second] = explode('.', $key, 2);
        $child = $this->body[$first] ?? null;

        return is_array($child) ? self::value($child, $second) : '';
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function value(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : '';
    }
}
