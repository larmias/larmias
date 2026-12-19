<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Support;

use Larmias\Ai\Bot\Exceptions\BotException;
use Larmias\Client\HttpClient;

use function ctype_digit;
use function in_array;
use function parse_url;
use function preg_match;
use function sprintf;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strrpos;
use function strtolower;
use function substr;
use function trim;

/**
 * 媒体资源下载器。
 *
 * 企业微信返回的下载地址 5 分钟内有效且已加密，
 * 每个地址对应独立的 aeskey，需要下载后立即解密落盘或上传。
 */
final class FileDownloader
{
    public const DEFAULT_MAX_BYTES = 20 * 1024 * 1024;

    /**
     * @param array<string, string> $headers
     * @param array<int, string> $allowedHosts 空数组表示不限制，支持精确主机与 *.example.com
     */
    public function __construct(
        private readonly ?HttpClient $client = null,
        private readonly float $timeout = 30.0,
        private readonly array $headers = [],
        private readonly int $maxBytes = self::DEFAULT_MAX_BYTES,
        private readonly array $allowedHosts = [],
        private readonly int $maxRedirects = 3,
    ) {
    }

    /**
     * 下载资源并返回原始内容与文件名（不解密）。
     *
     * @return array{content: string, filename: null|string}
     */
    public function fetch(string $url): array
    {
        $current = $url;
        $redirects = 0;
        $response = null;

        while (true) {
            $this->assertAllowedUrl($current);
            $options = [
                'timeout' => $this->timeout,
                'headers' => $this->headers,
                'allow_redirects' => $this->allowedHosts === [],
            ];
            $response = $this->client()->get($current, $options);
            $status = $response->getStatusCode();

            if ($this->allowedHosts !== [] && in_array($status, [301, 302, 303, 307, 308], true)) {
                $location = trim($response->getHeaderLine('Location'));

                if ($location !== '') {
                    if (++$redirects > $this->maxRedirects) {
                        throw new BotException(sprintf('下载媒体资源重定向次数超过上限 %d。', $this->maxRedirects));
                    }

                    $current = $this->resolveRedirect($current, $location);
                    continue;
                }
            }

            break;
        }

        $status = $response->getStatusCode();

        // 下载地址 5 分钟内有效，过期或鉴权失败都会返回 4xx/5xx，此时不能把错误页当成素材
        if ($status < 200 || $status >= 300) {
            throw new BotException(sprintf('下载媒体资源失败: HTTP %d', $status));
        }

        $maxBytes = $this->maxBytes;
        $lengthHeader = trim($response->getHeaderLine('Content-Length'));

        if ($maxBytes > 0 && $lengthHeader !== '' && ctype_digit($lengthHeader) && (int) $lengthHeader > $maxBytes) {
            throw new BotException(sprintf(
                '下载的媒体资源过大: %d 字节，超过上限 %d 字节。',
                (int) $lengthHeader,
                $maxBytes
            ));
        }

        $content = (string) $response->getBody();

        if ($maxBytes > 0 && strlen($content) > $maxBytes) {
            throw new BotException(sprintf(
                '下载的媒体资源过大: %d 字节，超过上限 %d 字节。',
                strlen($content),
                $maxBytes
            ));
        }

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

    /**
     * 校验 URL 协议与主机白名单.
     */
    private function assertAllowedUrl(string $url): void
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['host']) || $parts['host'] === '') {
            throw new BotException('下载媒体资源失败: 无效的下载地址。');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new BotException(sprintf('下载媒体资源失败: 不支持的地址协议 [%s]。', $scheme));
        }

        if ($this->allowedHosts === []) {
            return;
        }

        $host = strtolower((string) $parts['host']);

        foreach ($this->allowedHosts as $allowed) {
            if (! is_string($allowed)) {
                continue;
            }

            $pattern = strtolower(trim($allowed));

            if ($pattern === '') {
                continue;
            }

            if ($pattern === $host) {
                return;
            }

            if (str_starts_with($pattern, '*.') && str_ends_with($host, substr($pattern, 1))) {
                return;
            }
        }

        throw new BotException(sprintf('下载媒体资源失败: 主机 [%s] 不在白名单内。', $host));
    }

    /**
     * 将相对重定向地址解析为绝对 URL.
     */
    private function resolveRedirect(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }

        if (str_starts_with($location, '//') && preg_match('#^[a-z][a-z0-9+.-]*://#i', $base, $matches) === 1) {
            return substr($matches[0], 0, -2) . $location;
        }

        $parts = parse_url($base);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return $location;
        }

        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');

        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }

        $path = (string) ($parts['path'] ?? '/');
        $position = strrpos($path, '/');
        $directory = $position === false ? '/' : substr($path, 0, $position + 1);

        return $origin . $directory . $location;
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
