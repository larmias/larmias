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

    private function client(Response $response): HttpClient
    {
        $client = $this->createMock(HttpClient::class);
        $client->method('get')->willReturn($response);

        return $client;
    }
}
