<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Bot;

use Larmias\Ai\Bot\Exceptions\BotException;
use Larmias\Ai\Bot\Support\ContentDisposition;
use Larmias\Ai\Bot\Support\Crypto;
use Larmias\Ai\Bot\Support\Text;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function base64_encode;
use function chr;
use function mb_check_encoding;
use function openssl_encrypt;
use function random_bytes;
use function rtrim;
use function str_repeat;
use function str_starts_with;
use function strlen;
use function substr;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class CryptoTest extends TestCase
{
    public function testDecryptRoundTrip(): void
    {
        $content = '企业微信媒体文件内容';
        $key = random_bytes(32);
        $iv = substr($key, 0, 16);

        $encrypted = openssl_encrypt($content, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        self::assertIsString($encrypted);

        self::assertSame($content, Crypto::decrypt($encrypted, base64_encode($key)));
    }

    public function testDecryptAcceptsUnpaddedBase64Key(): void
    {
        $content = 'abc';
        $key = random_bytes(32);
        $encrypted = openssl_encrypt($content, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, substr($key, 0, 16));

        $aesKey = rtrim(base64_encode($key), '=');

        self::assertSame($content, Crypto::decrypt((string) $encrypted, $aesKey));
    }

    public function testDecryptHandlesPkcs7PaddedTo32Bytes(): void
    {
        $content = 'hello';
        $key = random_bytes(32);
        $iv = substr($key, 0, 16);

        // 官方按 32 字节对齐填充，填充值最大 32
        $pad = 32 - strlen($content) % 32;
        $plain = $content . str_repeat(chr($pad), $pad);

        $encrypted = openssl_encrypt($plain, 'AES-256-CBC', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
        self::assertIsString($encrypted);

        self::assertSame($content, Crypto::decrypt($encrypted, base64_encode($key)));
    }

    public function testDecryptRejectsInvalidKey(): void
    {
        $this->expectException(BotException::class);

        Crypto::decrypt('data', base64_encode(random_bytes(16)));
    }

    public function testDecryptRejectsWrongKey(): void
    {
        $key = random_bytes(32);
        $encrypted = openssl_encrypt('secret', 'AES-256-CBC', $key, OPENSSL_RAW_DATA, substr($key, 0, 16));
        self::assertIsString($encrypted);

        $this->expectException(BotException::class);

        Crypto::decrypt($encrypted, base64_encode(random_bytes(32)));
    }

    public function testDecryptRejectsTruncatedCiphertext(): void
    {
        $key = random_bytes(32);
        $encrypted = openssl_encrypt('secret', 'AES-256-CBC', $key, OPENSSL_RAW_DATA, substr($key, 0, 16));
        self::assertIsString($encrypted);

        $this->expectException(BotException::class);
        $this->expectExceptionMessage('密文长度不是 16 字节的倍数');

        Crypto::decrypt(substr($encrypted, 0, strlen($encrypted) - 3), base64_encode($key));
    }

    public function testTextLimitBytesKeepsUtf8Intact(): void
    {
        $text = str_repeat('中', 100);

        $limited = Text::limitBytes($text, 100);

        self::assertSame(99, strlen($limited));
        self::assertTrue(str_starts_with($text, $limited));
        self::assertTrue(mb_check_encoding($limited, 'UTF-8'));
        self::assertSame($text, Text::limitBytes($text, 1000));
    }

    public function testContentDispositionFilename(): void
    {
        self::assertSame(
            '报告 2026.pdf',
            ContentDisposition::filename("attachment; filename*=UTF-8''%E6%8A%A5%E5%91%8A%202026.pdf")
        );

        self::assertSame('a.txt', ContentDisposition::filename('attachment; filename="a.txt"'));
        self::assertSame('b.log', ContentDisposition::filename('attachment; filename=b.log'));
        self::assertNull(ContentDisposition::filename(null));
        self::assertNull(ContentDisposition::filename('attachment'));
    }

    public function testContentDispositionKeepsQuotedNameWithSpacesAndSemicolon(): void
    {
        self::assertSame(
            '季度 报告;2026.pdf',
            ContentDisposition::filename('attachment; filename="季度 报告;2026.pdf"')
        );
        self::assertSame('a b.txt', ContentDisposition::filename("attachment; filename='a b.txt'"));
        // 普通文件名不做 URL 解码，避免 %20 之类的字面量被改写
        self::assertSame('a%20b.txt', ContentDisposition::filename('attachment; filename=a%20b.txt'));
        self::assertNull(ContentDisposition::filename('attachment; filename=""'));
    }
}
