<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Bot;

use Larmias\Ai\Bot\Exceptions\BotException;
use Larmias\Ai\Bot\Support\FileDownloader;
use Larmias\Client\Http\Response;
use Larmias\Client\HttpClient;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function base64_encode;
use function openssl_encrypt;
use function random_bytes;
use function substr;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class FileDownloaderTest extends TestCase
{
    public function testFetchReturnsContentAndFilename(): void
    {
        $downloader = new FileDownloader($this->client(new Response(
            200,
            ['Content-Disposition' => 'attachment; filename="a b.txt"'],
            'raw-bytes'
        )));

        $result = $downloader->fetch('https://example.com/media');

        self::assertSame('raw-bytes', $result['content']);
        self::assertSame('a b.txt', $result['filename']);
    }

    public function testFetchRejectsNonSuccessfulStatus(): void
    {
        $downloader = new FileDownloader($this->client(new Response(403, [], 'forbidden')));

        $this->expectException(BotException::class);
        $this->expectExceptionMessage('HTTP 403');

        $downloader->fetch('https://example.com/media');
    }

    public function testFetchRejectsEmptyBody(): void
    {
        $downloader = new FileDownloader($this->client(new Response(200)));

        $this->expectException(BotException::class);

        $downloader->fetch('https://example.com/media');
    }

    public function testDownloadDecryptsWithAesKey(): void
    {
        $key = random_bytes(32);
        $encrypted = openssl_encrypt('plain', 'AES-256-CBC', $key, OPENSSL_RAW_DATA, substr($key, 0, 16));
        self::assertIsString($encrypted);

        $downloader = new FileDownloader($this->client(new Response(200, [], $encrypted)));

        $result = $downloader->download('https://example.com/media', base64_encode($key));

        self::assertSame('plain', $result['content']);
    }

    public function testDownloadWithoutAesKeyKeepsRawContent(): void
    {
        $downloader = new FileDownloader($this->client(new Response(200, [], 'raw')));

        self::assertSame('raw', $downloader->download('https://example.com/media')['content']);
    }

    public function testDownloadRejectsWrongAesKey(): void
    {
        $key = random_bytes(32);
        $encrypted = openssl_encrypt('plain', 'AES-256-CBC', $key, OPENSSL_RAW_DATA, substr($key, 0, 16));
        self::assertIsString($encrypted);

        $downloader = new FileDownloader($this->client(new Response(200, [], $encrypted)));

        $this->expectException(BotException::class);

        $downloader->download('https://example.com/media', base64_encode(random_bytes(32)));
    }

    public function testFetchRejectsHostOutsideWhitelist(): void
    {
        $downloader = new FileDownloader($this->client(new Response(200, [], 'ok')), allowedHosts: ['files.example.com']);

        $this->expectException(BotException::class);
        $this->expectExceptionMessage('不在白名单');

        $downloader->fetch('https://evil.example.net/media');
    }

    public function testFetchAcceptsWildcardHostAndRejectsApex(): void
    {
        $downloader = new FileDownloader(
            $this->client(new Response(200, [], 'ok')),
            allowedHosts: ['*.example.com']
        );

        self::assertSame('ok', $downloader->fetch('https://cdn.example.com/media')['content']);

        $this->expectException(BotException::class);
        $this->expectExceptionMessage('不在白名单');
        $downloader->fetch('https://example.com/media');
    }

    public function testFetchRejectsBodyExceedingMaxBytes(): void
    {
        $downloader = new FileDownloader($this->client(new Response(200, [], '1234567890')), maxBytes: 5);

        $this->expectException(BotException::class);
        $this->expectExceptionMessage('过大');

        $downloader->fetch('https://example.com/media');
    }

    public function testFetchRejectsContentLengthExceedingMaxBytes(): void
    {
        $downloader = new FileDownloader(
            $this->client(new Response(200, ['Content-Length' => '100'], 'ok')),
            maxBytes: 10
        );

        $this->expectException(BotException::class);
        $this->expectExceptionMessage('过大');

        $downloader->fetch('https://example.com/media');
    }

    public function testFetchRejectsRedirectToHostOutsideWhitelist(): void
    {
        $client = $this->createMock(HttpClient::class);
        $client->expects($this->once())->method('get')->willReturn(
            new Response(302, ['Location' => 'https://evil.example.net/file'], '')
        );
        $downloader = new FileDownloader($client, allowedHosts: ['allowed.example.com']);

        $this->expectException(BotException::class);
        $this->expectExceptionMessage('不在白名单');

        $downloader->fetch('https://allowed.example.com/start');
    }

    public function testFetchFollowsRedirectWithinWhitelist(): void
    {
        $client = $this->createMock(HttpClient::class);
        $client->expects($this->exactly(2))->method('get')->willReturnCallback(
            static function (string $url, array $options): Response {
                if ($url === 'https://allowed.example.com/start') {
                    self::assertFalse($options['allow_redirects']);

                    return new Response(302, ['Location' => '/files/media'], '');
                }

                return new Response(200, [], 'final');
            }
        );
        $downloader = new FileDownloader($client, allowedHosts: ['allowed.example.com']);

        self::assertSame('final', $downloader->fetch('https://allowed.example.com/start')['content']);
    }

    private function client(Response $response): HttpClient
    {
        $client = $this->createMock(HttpClient::class);
        $client->method('get')->willReturn($response);

        return $client;
    }
}
