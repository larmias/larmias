<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Message;

use Larmias\Ai\Bot\Protocol;

use function implode;
use function is_array;
use function is_string;

/**
 * 图文混排消息内容。
 */
final class MixedContent
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(private readonly array $data)
    {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function items(): array
    {
        $items = $this->data['msg_item'] ?? null;

        return is_array($items) ? $items : [];
    }

    /**
     * 拼接全部文本项。
     */
    public function text(): string
    {
        $texts = [];

        foreach ($this->items() as $item) {
            if (! is_array($item)) {
                continue;
            }

            if (($item['msgtype'] ?? null) === Protocol::MSG_TEXT) {
                $content = $item['text']['content'] ?? null;
                if (is_string($content)) {
                    $texts[] = $content;
                }
            }
        }

        return implode('', $texts);
    }

    /**
     * @return array<int, MediaRef>
     */
    public function images(): array
    {
        $images = [];

        foreach ($this->items() as $item) {
            if (! is_array($item)) {
                continue;
            }

            if (($item['msgtype'] ?? null) === Protocol::MSG_IMAGE) {
                $image = MediaRef::fromBody(Protocol::MSG_IMAGE, $item['image'] ?? null);
                if ($image !== null) {
                    $images[] = $image;
                }
            }
        }

        return $images;
    }

    /**
     * 从任意 mixed 结构中取文本，供 QuoteRef 复用。
     */
    public static function textOf(mixed $value): string
    {
        if (! is_array($value)) {
            return '';
        }

        return (new self($value))->text();
    }
}
