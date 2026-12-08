<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Support;

use Larmias\Ai\Bot\Exceptions\BotException;
use Larmias\Client\HttpClient;

use function sprintf;

/**
 * 媒体资源下载器。
 *
 * 企业微信返回的下载地址 5 分钟内有效且已加密，
 * 每个地址对应独立的 aeskey，需要下载后立即解密落盘或上传。
 */
final class FileDownloader
{
    public function __construct(
        private readonly ?HttpClient $client = null,
        private readonly float $timeout = 30.0,
        private readonly array $headers = [],
    ) {
    }

    /**
     * 下载资源并返回原始内容与文件名（不解密）。
     *
     * @return array{content: string, filename: null|string}
     */
    public function fetch(string $url): array
    {
        $response = $this->client()->get($url, [
            'timeout' => $this->timeout,
            'headers' => $this->headers,
        ]);

        $status = $response->getStatusCode();

        // 下载地址 5 分钟内有效，过期或鉴权失败都会返回 4xx/5xx，此时不能把错误页当成素材
        if ($status < 200 || $status >= 300) {
            throw new BotException(sprintf('下载媒体资源失败: HTTP %d', $status));
        }

        $content = (string) $response->getBody();
        if ($content === '') {
            throw new BotException('下载的媒体资源为空。');
        }

        return [
            'content' => $content,
            'filename' => ContentDisposition::filename($response->getHeaderLine('Content-Disposition')),
        ];
    }

    /**
     * 下载并按 aeskey 解密，未提供 aeskey 时返回原始内容。
     *
     * @return array{content: string, filename: null|string}
     */
    public function download(string $url, ?string $aesKey = null): array
    {
        $result = $this->fetch($url);

        if ($aesKey === null || $aesKey === '') {
            return $result;
        }

        $result['content'] = Crypto::decrypt($result['content'], $aesKey);

        return $result;
    }

    private function client(): HttpClient
    {
        return $this->client ?? new HttpClient([
            'timeout' => $this->timeout,
            'headers' => $this->headers,
            'allow_redirects' => true,
        ]);
    }
}
