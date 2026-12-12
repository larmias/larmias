<?php

declare(strict_types=1);

namespace LarmiasTest\HttpMessage;

use Larmias\Http\Message\Stream;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class StreamTest extends TestCase
{
    public function testCreateWithString(): void
    {
        $stream = Stream::create('Hello World');

        $this->assertInstanceOf(Stream::class, $stream);
        $this->assertEquals('Hello World', (string) $stream);
        $this->assertTrue($stream->isReadable());
        $this->assertTrue($stream->isWritable());
        $this->assertTrue($stream->isSeekable());
    }

    public function testCreateWithResource(): void
    {
        $resource = fopen('php://temp', 'r+');
        fwrite($resource, 'Test Content');
        fseek($resource, 0);

        $stream = Stream::create($resource);

        $this->assertInstanceOf(Stream::class, $stream);
        $this->assertEquals('Test Content', $stream->getContents());
    }

    public function testGetSize(): void
    {
        $contents = 'Hello World';
        $stream = Stream::create($contents);
        $this->assertEquals(strlen($contents), $stream->getSize());
    }

    public function testGetSizeWithDetachedStream(): void
    {
        $stream = Stream::create('Hello World');
        $stream->detach();
        $this->assertNull($stream->getSize());
    }

    public function testTell(): void
    {
        $stream = Stream::create('Hello World');
        $stream->seek(5);

        $this->assertEquals(5, $stream->tell());
    }

    public function testEof(): void
    {
        $stream = Stream::create('Hello');
        $content = $stream->getContents();

        $this->assertTrue($stream->eof());

        $stream->rewind();
        $this->assertFalse($stream->eof());
    }

    public function testIsSeekable(): void
    {
        $stream = Stream::create('Hello World');
        $this->assertTrue($stream->isSeekable());

        $resource = fopen('php://temp', 'r+');
        $meta = stream_get_meta_data($resource);
        $seekable = $meta['seekable'];

        $this->assertEquals($seekable, (new Stream($resource))->isSeekable());
    }

    public function testReadRemainingContentsFromSocket(): void
    {
        [$socket, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        fwrite($peer, 'hello');
        fclose($peer);
        $stream = Stream::create($socket);
        self::assertFalse($stream->isSeekable());
        self::assertSame('he', $stream->read(2));
        self::assertSame('llo', $stream->getContents());
        self::assertSame('', $stream->getContents());
    }

    public function testSeek(): void
    {
        $stream = Stream::create('Hello World');
        $stream->seek(6);

        $this->assertEquals('World', $stream->getContents());
    }

    public function testRewind(): void
    {
        $stream = Stream::create('Hello World');
        $stream->seek(6);
        $this->assertEquals('World', $stream->getContents());

        $stream->rewind();
        $this->assertEquals('Hello World', $stream->getContents());
    }

    public function testIsWritable(): void
    {
        $readStream = fopen('php://temp', 'r');
        $readableStream = new Stream($readStream);
        $this->assertFalse($readableStream->isWritable());

        $writeStream = fopen('php://temp', 'w+');
        $writableStream = new Stream($writeStream);
        $this->assertTrue($writableStream->isWritable());
    }

    public function testWrite(): void
    {
        $stream = Stream::create('');
        $bytesWritten = $stream->write('Hello');

        $this->assertEquals(5, $bytesWritten);
        $this->assertEquals('Hello', (string) $stream);
    }

    public function testWriteToNonWritableStream(): void
    {
        $resource = fopen('php://temp', 'r');
        $stream = new Stream($resource);

        $this->expectException(RuntimeException::class);
        $stream->write('test');
    }

    public function testRead(): void
    {
        $stream = Stream::create('Hello World');
        $stream->rewind();
        $content = $stream->read(5);

        $this->assertEquals('Hello', $content);
        $this->assertEquals(' ', $stream->read(1));
    }

    public function testGetContents(): void
    {
        $stream = Stream::create('Hello World');
        $stream->rewind();
        $this->assertEquals('Hello World', $stream->getContents());

        $stream->rewind();
        $stream->seek(6);
        $this->assertEquals('World', $stream->getContents());
    }

    public function testGetContentsWithDetachedStream(): void
    {
        $stream = Stream::create('Hello World');
        $stream->detach();

        $this->expectException(RuntimeException::class);
        $stream->getContents();
    }

    public function testGetMetadata(): void
    {
        $stream = Stream::create('Hello World');
        $meta = $stream->getMetadata();

        $this->assertIsArray($meta);
        $this->assertArrayHasKey('uri', $meta);
        $this->assertArrayHasKey('mode', $meta);

        $uri = $stream->getMetadata('uri');
        $this->assertIsString($uri);
    }

    public function testGetMetadataWithDetachedStream(): void
    {
        $stream = Stream::create('Hello World');
        $stream->detach();

        $this->assertEquals([], $stream->getMetadata());
        $this->assertNull($stream->getMetadata('uri'));
    }

    public function testClose(): void
    {
        $stream = Stream::create('Hello World');
        $resource = $stream->detach();

        $this->assertIsResource($resource);
        $this->assertNull($stream->detach());
    }

    public function testDetach(): void
    {
        $stream = Stream::create('Hello World');
        $resource = $stream->detach();

        $this->assertIsResource($resource);
        $this->assertNull($stream->detach());

        $this->assertFalse($stream->isReadable());
        $this->assertFalse($stream->isWritable());
        $this->assertFalse($stream->isSeekable());
    }

    public function testStringCast(): void
    {
        $stream = Stream::create('Hello World');
        $this->assertEquals('Hello World', (string) $stream);
    }

    public function testStringCastWithException(): void
    {
        $resource = fopen('php://temp', 'r+');
        $stream = new Stream($resource);
        fclose($resource);
        $this->assertEquals('', (string) $stream);
    }

    public function testStreamPropertiesAfterDetach(): void
    {
        $stream = Stream::create('Hello World');
        $this->assertTrue($stream->isReadable());
        $this->assertTrue($stream->isWritable());
        $this->assertTrue($stream->isSeekable());

        $stream->detach();
        $this->assertFalse($stream->isReadable());
        $this->assertFalse($stream->isWritable());
        $this->assertFalse($stream->isSeekable());
        $this->assertTrue($stream->eof());
        $this->assertSame([], $stream->getMetadata());
    }

    public function testTellAfterDetachThrows(): void
    {
        $stream = Stream::create('Hello World');
        $stream->detach();

        $this->expectException(RuntimeException::class);
        $stream->tell();
    }
}
