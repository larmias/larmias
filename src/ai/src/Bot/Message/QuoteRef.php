<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Message;

use Larmias\Ai\Bot\Protocol;

use function is_array;
use function is_string;

/**
 * 引用消息（用户引用了历史消息）。
 */
final class QuoteRef
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(private readonly array $data)
    {
    }

    public function type(): string
    {
        return is_string($this->data['msgtype'] ?? null) ? $this->data['msgtype'] : '';
    }

    /**
     * 引用内容中的文本部分，图片等内容返回空串。
     */
    public function content(): string
    {
        return match ($this->type()) {
            Protocol::MSG_TEXT => self::string($this->data['text']['content'] ?? null),
            Protocol::MSG_VOICE => self::string($this->data['voice']['content'] ?? null),
            Protocol::MSG_MIXED => MixedContent::textOf($this->data['mixed'] ?? null),
            default => '',
        };
    }

    public function image(): ?MediaRef
    {
        return MediaRef::fromBody(Protocol::MSG_IMAGE, $this->data['image'] ?? null);
    }

    public function file(): ?MediaRef
    {
        return MediaRef::fromBody(Protocol::MSG_FILE, $this->data['file'] ?? null);
    }

    public function mixed(): ?MixedContent
    {
        $mixed = $this->data['mixed'] ?? null;

        return is_array($mixed) ? new MixedContent($mixed) : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function raw(): array
    {
        return $this->data;
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
