<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Reply;

use Larmias\Ai\Bot\Exceptions\BotException;

use function base64_decode;
use function base64_encode;
use function file_get_contents;
use function is_array;
use function is_file;
use function is_string;
use function md5;

/**
 * 图文混排项（仅流式消息 finish=true 时支持）。
 *
 * 图片以 Base64 传输，单图编码前不超过 10M，需同时提供内容 MD5。
 */
final class ImageItem
{
    public function __construct(
        private readonly string $base64,
        private readonly string $md5,
    ) {
    }

    public static function fromContent(string $content): self
    {
        if ($content === '') {
            throw new BotException('图文混排的图片内容为空。');
        }

        return new self(base64_encode($content), md5($content));
    }

    public static function fromFile(string $path): self
    {
        if (! is_file($path)) {
            throw new BotException('图片文件不存在: ' . $path);
        }

        $content = file_get_contents($path);

        if ($content === false) {
            throw new BotException('图片文件读取失败: ' . $path);
        }

        return self::fromContent($content);
    }

    public static function fromBase64(string $base64, ?string $md5 = null): self
    {
        if ($md5 === null) {
            $content = base64_decode($base64, true);

            if ($content === false || $content === '') {
                throw new BotException('图文混排的 base64 内容不合法。');
            }

            // 协议里的 md5 是图片原始字节的摘要，不是 base64 字符串的摘要
            $md5 = md5($content);
        }

        return new self($base64, $md5);
    }

    /**
     * @return array{msgtype: string, image: array{base64: string, md5: string}}
     */
    public function toArray(): array
    {
        return [
            'msgtype' => 'image',
            'image' => ['base64' => $this->base64, 'md5' => $this->md5],
        ];
    }

    /**
     * 统一成协议数组，接受 ImageItem、base64 字符串或 {base64, md5} 数组。
     *
     * @return null|array<string, mixed>
     */
    public static function normalize(mixed $item): ?array
    {
        if ($item instanceof self) {
            return $item->toArray();
        }

        if (is_string($item) && $item !== '') {
            try {
                return self::fromBase64($item)->toArray();
            } catch (BotException) {
                return null;
            }
        }

        if (is_array($item) && is_string($item['base64'] ?? null)) {
            try {
                return self::fromBase64(
                    $item['base64'],
                    is_string($item['md5'] ?? null) ? $item['md5'] : null
                )->toArray();
            } catch (BotException) {
                return null;
            }
        }

        return null;
    }
}
