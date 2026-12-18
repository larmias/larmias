<?php

declare(strict_types=1);

namespace LarmiasTest\Client;

use Larmias\Client\HttpClient;
use Larmias\Client\TcpClient;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use function fclose;
use function filesize;
use function is_file;
use function is_readable;
use function microtime;
use function min;
use function str_repeat;
use function stream_wrapper_register;
use function stream_wrapper_unregister;
use function strlen;
use function time;

/**
 * 大文件 multipart 分块上传测试。
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class MultipartStreamingTest extends TestCase
{
    private const PROTOCOL = 'larmias-stream';

    protected function setUp(): void
    {
        parent::setUp();
        MultipartStreamWrapper::reset();
        stream_wrapper_register(self::PROTOCOL, MultipartStreamWrapper::class);
    }

    protected function tearDown(): void
    {
        stream_wrapper_unregister(self::PROTOCOL);
        parent::tearDown();
    }

    public function testPrepareComputesLengthWithoutReadingFile(): void
    {
        MultipartStreamWrapper::$size = 300000;
        $client = new MultipartExposeClient();
        $files = [
            'upload' => [
                'path' => self::PROTOCOL . '://big.bin',
                'name' => 'big.bin',
                'type' => 'application/octet-stream',
            ],
        ];
        $form = ['note' => 'hello'];

        $multipart = $client->prepare($files, $form, 'boundary123');
        self::assertSame(0, MultipartStreamWrapper::$openCount, '准备阶段不能打开文件');
        self::assertSame(0, MultipartStreamWrapper::$readCount, '准备阶段不能读取文件内容');

        $legacy = $client->legacy($files, $form, 'boundary123');
        self::assertSame(strlen($legacy), $multipart['length'], '分块长度必须与完整 body 长度一致');
    }

    public function testSendMultipartReadsFileInChunksAndPreservesBody(): void
    {
        MultipartStreamWrapper::$size = 300000;
        $client = new MultipartExposeClient();
        $files = [
            'upload' => [
                'path' => self::PROTOCOL . '://big.bin',
                'name' => 'big.bin',
                'type' => 'text/plain',
            ],
        ];
        $form = ['note' => 'hello'];
        $multipart = $client->prepare($files, $form, 'boundary123');
        $expected = $client->legacy($files, $form, 'boundary123');
        MultipartStreamWrapper::resetCounters();

        $tcp = new MultipartRecordingTcpClient();
        $head = "POST /upload HTTP/1.1\r\nHost: localhost\r\n\r\n";
        $client->stream($tcp, $head, $multipart, microtime(true) + 5);

        $body = substr(implode('', $tcp->chunks), strlen($head));
        self::assertSame($expected, $body);
        self::assertGreaterThan(3, count($tcp->chunks), '大文件必须拆成多次发送');
        self::assertGreaterThan(1, MultipartStreamWrapper::$readCount);
        self::assertLessThanOrEqual(65536, MultipartStreamWrapper::$maxReadRequest, '单次读取不得超过分块大小');
        self::assertSame(MultipartStreamWrapper::$openCount, MultipartStreamWrapper::$closeCount, '上传完成后必须关闭文件句柄');
    }

    public function testSendFailureAndTimeoutThrowAndCloseFile(): void
    {
        MultipartStreamWrapper::$size = 200000;
        $client = new MultipartExposeClient();
        $files = ['upload' => self::PROTOCOL . '://big.bin'];
        $multipart = $client->prepare($files, [], 'boundary');

        $tcp = new MultipartRecordingTcpClient();
        $tcp->failAt = 3;
        try {
            $client->stream($tcp, "POST / HTTP/1.1\r\n\r\n", $multipart, microtime(true) + 5);
            self::fail('写入失败必须抛出异常');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('send failed', $e->getMessage());
        }
        self::assertSame(MultipartStreamWrapper::$openCount, MultipartStreamWrapper::$closeCount, '失败时也必须关闭文件句柄');

        $tcp = new MultipartRecordingTcpClient();
        try {
            $client->stream($tcp, "POST / HTTP/1.1\r\n\r\n", $multipart, microtime(true) - 1);
            self::fail('发送超时必须抛出异常');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('timed out', $e->getMessage());
        }
    }

    public function testEmptyFileAndMissingFileValidation(): void
    {
        MultipartStreamWrapper::$size = 0;
        $client = new MultipartExposeClient();
        $multipart = $client->prepare(['empty' => self::PROTOCOL . '://empty.bin'], ['a' => 'b'], 'b');
        $expected = $client->legacy(['empty' => self::PROTOCOL . '://empty.bin'], ['a' => 'b'], 'b');
        $tcp = new MultipartRecordingTcpClient();
        $client->stream($tcp, 'HEAD', $multipart, microtime(true) + 1);
        self::assertSame($expected, substr(implode('', $tcp->chunks), 4));
        self::assertSame(MultipartStreamWrapper::$openCount, MultipartStreamWrapper::$closeCount);

        $this->expectException(\InvalidArgumentException::class);
        $client->prepare(['missing' => self::PROTOCOL . '://missing.bin'], [], 'b');
    }
}

class MultipartExposeClient extends HttpClient
{
    public function prepare(array $files, array $formData, string $boundary): array
    {
        return $this->prepareMultipart($files, $formData, $boundary);
    }

    public function legacy(array $files, array $formData, string $boundary): string
    {
        return $this->buildMultipartBody($files, $formData, $boundary);
    }

    public function stream(TcpClient $client, string $head, array $multipart, ?float $deadline): void
    {
        $this->sendMultipartRequest($client, $head, $multipart, $deadline);
    }
}

class MultipartRecordingTcpClient extends TcpClient
{
    public array $chunks = [];

    public array $options = [];

    public int $failAt = -1;

    public function __construct()
    {
    }

    public function __destruct()
    {
    }

    public function send(string $data, array $options = []): int|false
    {
        $this->chunks[] = $data;
        $this->options[] = $options;
        if ($this->failAt > 0 && count($this->chunks) === $this->failAt) {
            return false;
        }
        return strlen($data);
    }
}

class MultipartStreamWrapper
{
    public static int $size = 0;

    public static int $openCount = 0;

    public static int $closeCount = 0;

    public static int $readCount = 0;

    public static int $maxReadRequest = 0;

    public $context;

    private int $position = 0;

    public static function reset(): void
    {
        self::$size = 0;
        self::resetCounters();
        self::$closeCount = 0;
    }

    public static function resetCounters(): void
    {
        self::$openCount = 0;
        self::$closeCount = 0;
        self::$readCount = 0;
        self::$maxReadRequest = 0;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if (str_ends_with($path, 'missing.bin')) {
            return false;
        }
        ++self::$openCount;
        $this->position = 0;
        return true;
    }

    public function stream_read(int $count): string|false
    {
        ++self::$readCount;
        self::$maxReadRequest = max(self::$maxReadRequest, $count);
        $remaining = self::$size - $this->position;
        if ($remaining <= 0) {
            return '';
        }
        $length = min($count, $remaining);
        $this->position += $length;
        return str_repeat('a', $length);
    }

    public function stream_eof(): bool
    {
        return $this->position >= self::$size;
    }

    public function stream_stat(): array
    {
        return self::statArray();
    }

    public function url_stat(string $path, int $flags): array|false
    {
        if (str_ends_with($path, 'missing.bin')) {
            return false;
        }
        return self::statArray();
    }

    public function stream_close(): void
    {
        ++self::$closeCount;
    }

    private static function statArray(): array
    {
        $mode = 0100444;
        $size = self::$size;
        $now = time();
        return [
            0 => 0, 1 => 0, 2 => $mode, 3 => 1, 4 => 0, 5 => 0, 6 => 0,
            7 => $size, 8 => $now, 9 => $now, 10 => $now, 11 => -1, 12 => -1,
            'dev' => 0, 'ino' => 0, 'mode' => $mode, 'nlink' => 1, 'uid' => 0,
            'gid' => 0, 'rdev' => 0, 'size' => $size, 'atime' => $now,
            'mtime' => $now, 'ctime' => $now, 'blksize' => -1, 'blocks' => -1,
        ];
    }
}
