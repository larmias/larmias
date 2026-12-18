<?php

declare(strict_types=1);

namespace LarmiasTest\Client;

use Larmias\Client\Http\CookieJar;
use Larmias\Client\Http\Protocol;
use Larmias\Client\Http\StreamParser;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use function fclose;
use function fopen;
use function gmdate;
use function implode;
use function is_resource;
use function is_string;
use function rewind;
use function str_repeat;
use function strlen;
use function substr;
use function time;

/**
 * HTTP 元数据上限与 Cookie 作用域回归测试。
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class HttpMetadataCookieTest extends TestCase
{
    public function testChunkSizeLineLimitIsCheckedBeforeNewlineArrives(): void
    {
        $limit = $this->constant(StreamParser::class, 'MAX_CHUNK_SIZE_LINE_SIZE');
        $parser = $this->chunkedParser();

        $thrownAt = 0;
        try {
            for ($i = 1; $i <= $limit + 1; ++$i) {
                $parser->push('a');
                $thrownAt = $i;
            }
        } catch (RuntimeException $e) {
            self::assertStringContainsString('chunk metadata', $e->getMessage());
        }

        self::assertSame($limit, $thrownAt, '超长 chunk-size 行必须在到达上限时立即抛异常');
    }

    public function testChunkExtensionAndExactBoundary(): void
    {
        $limit = $this->constant(StreamParser::class, 'MAX_CHUNK_SIZE_LINE_SIZE');
        $parser = $this->chunkedParser();
        try {
            $parser->push('1;' . str_repeat('x', $limit) . "\r\n");
            self::fail('超长 chunk 扩展必须抛异常');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('chunk metadata', $e->getMessage());
        }

        $parser = $this->chunkedParser();
        $line = '1;' . str_repeat('x', $limit - 2);
        self::assertSame($limit, strlen($line));
        $chunks = [];
        foreach ($parser->push($line . "\r\na\r\n0\r\n\r\n") as $event) {
            if (is_string($event)) {
                $chunks[] = $event;
            }
        }
        self::assertSame('a', implode('', $chunks));
        self::assertTrue($parser->isComplete());
    }

    public function testTrailerLineCountAndTotalLimits(): void
    {
        $lineLimit = $this->constant(StreamParser::class, 'MAX_TRAILER_LINE_SIZE');
        $parser = $this->chunkedParser();
        $parser->push("0\r\n");
        try {
            $parser->push(str_repeat('a', $lineLimit + 1) . "\r\n\r\n");
            self::fail('超长 Trailer 行必须抛异常');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('trailer', $e->getMessage());
        }

        $parser = $this->chunkedParser();
        $parser->push("0\r\n");
        try {
            for ($i = 0; $i < 9; ++$i) {
                $parser->push(str_repeat('a', 8000) . "\r\n");
            }
            self::fail('Trailer 总字节超限必须抛异常');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('trailers too large', $e->getMessage());
        }

        $parser = $this->chunkedParser();
        $parser->push("0\r\n");
        try {
            for ($i = 0; $i < 129; ++$i) {
                $parser->push("X: 1\r\n");
            }
            self::fail('Trailer 行数超限必须抛异常');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('trailers too large', $e->getMessage());
        }
    }

    public function testTrailerLineWithoutNewlineIsLimited(): void
    {
        $lineLimit = $this->constant(StreamParser::class, 'MAX_TRAILER_LINE_SIZE');
        $parser = $this->chunkedParser();
        $parser->push("0\r\n");
        try {
            $parser->push(str_repeat('a', $lineLimit + 1));
            self::fail('未结束的超长 Trailer 行必须抛异常');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('trailer', $e->getMessage());
        }
    }

    public function testLargeChunkBodyIsNotAffectedByMetadataLimits(): void
    {
        $parser = $this->chunkedParser();
        $body = str_repeat('b', 100000);
        $wire = '186a0' . "\r\n" . $body . "\r\n0\r\n\r\n";
        $chunks = [];
        foreach ([0, 8192] as $offset) {
            $part = $offset === 0 ? substr($wire, 0, 8192) : substr($wire, 8192);
            foreach ($parser->push($part) as $event) {
                if (is_string($event)) {
                    $chunks[] = $event;
                }
            }
        }
        self::assertSame($body, implode('', $chunks));
        self::assertTrue($parser->isComplete());
    }

    public function testSinkProtocolAlsoRejectsOversizedChunkMetadata(): void
    {
        $sink = fopen('php://temp', 'w+b');
        $protocol = new Protocol(false, $sink);
        try {
            $protocol->push("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n");
            $protocol->push(str_repeat('a', $this->constant(StreamParser::class, 'MAX_CHUNK_SIZE_LINE_SIZE') + 1));
            self::fail('sink 路径同样必须拒绝超长元数据');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('chunk metadata', $e->getMessage());
        } finally {
            if (is_resource($sink)) {
                rewind($sink);
                fclose($sink);
            }
        }
    }

    public function testCookieDomainMatrix(): void
    {
        $jar = new CookieJar();
        $jar->store([
            'single=1; Domain=com; Path=/',
            'other=1; Domain=evil.com; Path=/',
            'parent=1; Domain=example.com; Path=/',
            'child=1; Domain=sub.example.com; Path=/',
            'dotted=1; Domain=.example.com; Path=/',
        ], 'example.com', '/');

        self::assertSame('', $jar->headerFor('evil.com', '/', true));
        self::assertSame('parent=1; dotted=1', $jar->headerFor('a.example.com', '/', true));
        self::assertStringNotContainsString('single=', $jar->headerFor('example.com', '/', true));
        self::assertStringNotContainsString('child=', $jar->headerFor('example.com', '/', true));

        $ipJar = new CookieJar();
        $ipJar->store([
            'external=1; Domain=example.com; Path=/',
            'suffix=1; Domain=0.0.1; Path=/',
            'same=1; Domain=127.0.0.1; Path=/',
        ], '127.0.0.1', '/');
        self::assertSame('same=1', $ipJar->headerFor('127.0.0.1', '/', true));
        self::assertSame('', $ipJar->headerFor('127.0.0.2', '/', true));
    }

    public function testCookiePathDefaultsAndBoundary(): void
    {
        $jar = new CookieJar();
        $jar->store([
            'empty=1; Path=',
            'relative=1; Path=admin',
            'noPath=1',
            'admin=1; Path=/admin',
        ], 'example.com', '/dir/page');

        self::assertSame('empty=1; relative=1; noPath=1', $jar->headerFor('example.com', '/dir/other', true));
        self::assertSame('', $jar->headerFor('example.com', '/other', true));

        $jar = new CookieJar();
        $jar->store(['admin=1; Path=/admin'], 'example.com', '/');
        self::assertSame('admin=1', $jar->headerFor('example.com', '/admin', true));
        self::assertSame('admin=1', $jar->headerFor('example.com', '/admin/user', true));
        self::assertSame('', $jar->headerFor('example.com', '/administrator', true));
    }

    public function testCookieIdentityReplacementAndDeletion(): void
    {
        $jar = new CookieJar();
        $jar->store(['sid=1; Path=/'], 'example.com', '/');
        self::assertSame('', $jar->headerFor('sub.example.com', '/', true));

        $jar->store(['sid=2; Domain=example.com; Path=/'], 'example.com', '/');
        self::assertSame('sid=2', $jar->headerFor('example.com', '/', true));
        self::assertSame('sid=2', $jar->headerFor('sub.example.com', '/', true));

        $jar->store(['sid=; Path=/; Max-Age=0'], 'example.com', '/');
        self::assertSame('', $jar->headerFor('example.com', '/', true));
        self::assertSame('', $jar->headerFor('sub.example.com', '/', true));

        $jar->store(['domain=1; Domain=example.com; Path=/'], 'example.com', '/');
        $jar->store(['domain=; Path=/; Max-Age=-1'], 'example.com', '/');
        self::assertSame('', $jar->headerFor('sub.example.com', '/', true));
    }

    public function testCookieLongerPathFirstAndCreationOrder(): void
    {
        $jar = new CookieJar();
        $jar->store([
            'first=1; Path=/',
            'second=2; Path=/',
            'deep=1; Path=/a/b',
            'mid=1; Path=/a',
        ], 'example.com', '/');

        self::assertSame('deep=1; mid=1; first=1; second=2', $jar->headerFor('example.com', '/a/b/c', true));

        $jar->store(['first=updated; Path=/'], 'example.com', '/');
        self::assertSame('deep=1; mid=1; first=updated; second=2', $jar->headerFor('example.com', '/a/b/c', true));
    }

    public function testCookieMaxAgeValidationAndPriority(): void
    {
        $future = gmdate('D, d M Y H:i:s', time() + 3600) . ' GMT';
        $past = gmdate('D, d M Y H:i:s', time() - 3600) . ' GMT';

        foreach (['-', '-abc', 'abc', '+1', ''] as $invalid) {
            $jar = new CookieJar();
            $jar->store(["a=1; Max-Age={$invalid}; Expires={$future}"], 'example.com', '/');
            self::assertSame('a=1', $jar->headerFor('example.com', '/', true), '非法 Max-Age 应回退到 Expires: ' . $invalid);
        }

        $jar = new CookieJar();
        $jar->store(["a=1; Expires={$future}; Max-Age=0"], 'example.com', '/');
        self::assertSame('', $jar->headerFor('example.com', '/', true));

        $jar = new CookieJar();
        $jar->store(["a=1; Max-Age=0; Expires={$future}"], 'example.com', '/');
        self::assertSame('', $jar->headerFor('example.com', '/', true));

        $jar = new CookieJar();
        $jar->store(["a=1; Expires={$past}; Max-Age=3600"], 'example.com', '/');
        $jar->store(["b=1; Max-Age=3600; Expires={$past}"], 'example.com', '/');
        self::assertSame('a=1; b=1', $jar->headerFor('example.com', '/', true));

        $jar = new CookieJar();
        $jar->store(['huge=1; Max-Age=999999999999999999999', 'negative=1; Max-Age=-999999999999999999999'], 'example.com', '/');
        self::assertSame('huge=1', $jar->headerFor('example.com', '/', true));
    }

    public function testCookieSecureRequiresSecureChannel(): void
    {
        $jar = new CookieJar();
        $jar->store(['secure=1; Path=/; Secure', 'plain=1; Path=/'], 'example.com', '/', false);
        self::assertSame('plain=1', $jar->headerFor('example.com', '/', false));
        self::assertSame('plain=1', $jar->headerFor('example.com', '/', true));

        $jar->store(['secure=1; Path=/; Secure'], 'example.com', '/', true);
        self::assertSame('plain=1; secure=1', $jar->headerFor('example.com', '/', true));
    }

    private function chunkedParser(): StreamParser
    {
        $parser = new StreamParser();
        $parser->push("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n");
        return $parser;
    }

    private function constant(string $class, string $name): int
    {
        $reflection = new ReflectionClass($class);
        $constant = $reflection->getReflectionConstant($name);
        self::assertNotFalse($constant);
        return (int)$constant->getValue();
    }
}
