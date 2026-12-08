<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Message;

use function is_array;
use function is_string;

/**
 * 媒体资源引用（图片 / 文件 / 视频）。
 *
 * 下载地址 5 分钟内有效，aeskey 每条链接独立，需配合 BotClient::download() 解密。
 */
final class MediaRef
{
    public function __construct(
        private readonly string $type,
        private readonly string $url,
        private readonly ?string $aesKey = null,
    ) {
    }

    public static function fromBody(string $type, mixed $value): ?self
    {
        if (! is_array($value)) {
            return null;
        }

        $url = $value['url'] ?? null;

        if (! is_string($url) || $url === '') {
            return null;
        }

        $aesKey = $value['aeskey'] ?? null;

        return new self($type, $url, is_string($aesKey) && $aesKey !== '' ? $aesKey : null);
    }

    public function type(): string
    {
        return $this->type;
    }

    public function url(): string
    {
        return $this->url;
    }

    public function aesKey(): ?string
    {
        return $this->aesKey;
    }

    public function isEncrypted(): bool
    {
        return $this->aesKey !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $result = ['url' => $this->url];

        if ($this->aesKey !== null) {
            $result['aeskey'] = $this->aesKey;
        }

        return $result;
    }
}
