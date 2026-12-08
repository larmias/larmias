<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Message;

use Larmias\Ai\Bot\Protocol;

use function explode;
use function is_array;
use function is_int;
use function is_string;

/**
 * 收到的事件回调（aibot_event_callback）。
 *
 * 常见事件：enter_chat（进入会话）、template_card_event（卡片按钮点击）、
 * feedback_event（用户反馈）、disconnected_event（被新连接踢下线）。
 */
final class IncomingEvent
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
     * @param array<string, mixed> $frame
     */
    public static function fromFrame(array $frame): ?self
    {
        $body = $frame['body'] ?? null;

        if (! is_array($body) || ! is_array($body['event'] ?? null)) {
            return null;
        }

        return new self($body, IncomingMessage::headerReqId($frame));
    }

    public function type(): string
    {
        return $this->string('event.eventtype', nested: true);
    }

    public function is(string $type): bool
    {
        return $this->type() === $type;
    }

    /**
     * 用户点击的按钮 key（template_card_event）。
     */
    public function eventKey(): ?string
    {
        $key = $this->body['event']['event_key'] ?? null;

        return is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * 卡片任务 id（template_card_event），更新卡片时需回传同一 task_id。
     */
    public function taskId(): ?string
    {
        $taskId = $this->body['event']['task_id'] ?? null;

        return is_string($taskId) && $taskId !== '' ? $taskId : null;
    }

    public function id(): string
    {
        return $this->string('msgid');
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

    public function userId(): string
    {
        $from = $this->body['from'] ?? null;

        return is_array($from) && is_string($from['userid'] ?? null) ? $from['userid'] : '';
    }

    public function corpId(): ?string
    {
        $from = $this->body['from'] ?? null;
        $corpId = is_array($from) ? ($from['corpid'] ?? null) : null;

        return is_string($corpId) && $corpId !== '' ? $corpId : null;
    }

    public function createdAt(): ?int
    {
        $time = $this->body['create_time'] ?? null;

        return is_int($time) ? $time : null;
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

    private function string(string $key, bool $nested = false): string
    {
        if (! $nested) {
            $value = $this->body[$key] ?? null;

            return is_string($value) ? $value : '';
        }

        [$first, $second] = explode('.', $key, 2);
        $child = $this->body[$first] ?? null;

        if (! is_array($child)) {
            return '';
        }

        $value = $child[$second] ?? null;

        return is_string($value) ? $value : '';
    }
}
