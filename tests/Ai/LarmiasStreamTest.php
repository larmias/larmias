<?php

declare(strict_types=1);

namespace LarmiasTest\Ai;

use Larmias\Ai\Http\LarmiasStream;
use Larmias\Client\Http\Response as ClientResponse;
use Larmias\Client\Http\SseEvent;
use LarmiasTest\Ai\Fixtures\FakeChannel;
use LarmiasTest\Ai\Fixtures\FakeClient;
use NeuronAI\Exceptions\HttpException;
use NeuronAI\HttpClient\HttpRequest;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
class LarmiasStreamTest extends TestCase
{
    public function testSseEventIsRewrittenAsDataLine(): void
    {
        $stream = $this->stream();

        $stream->write((new SseEvent())->setData('{"choices":[]}'));

        $this->assertSame("data: {\"choices\":[]}\n", $stream->readLine());
        $this->assertSame("\n", $stream->readLine());
        $this->assertTrue($stream->eof());
    }

    public function testReadLineSplitsMultiLinePayload(): void
    {
        $stream = $this->stream();

        $stream->write((new SseEvent())->setData('first'));
        $stream->write((new SseEvent())->setData('second'));

        $this->assertSame("data: first\n", $stream->readLine());
        $this->assertSame("\n", $stream->readLine());
        $this->assertSame("data: second\n", $stream->readLine());
        $this->assertSame("\n", $stream->readLine());
        $this->assertSame('', $stream->readLine());
    }

    public function testSplitLineWaitsForMoreBytesAndReturnsFinalUnterminatedLine(): void
    {
        $process = new \Symfony\Component\Process\Process([PHP_BINARY, __DIR__ . '/fixtures/split_line.php']);
        $process->setTimeout(5)->mustRun();
        self::assertSame(["{}\n", 'last', true, ''], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testReadReturnsRequestedLength(): void
    {
        $stream = $this->stream();

        $stream->write('abcdef');

        $this->assertSame('ab', $stream->read(2));
        $this->assertSame('cdef', $stream->read(10));
        $this->assertSame('', $stream->read(10));
    }

    public function testErrorResponseThrowsWhenStreamEnds(): void
    {
        $stream = $this->stream();

        $stream->write(new ClientResponse(401, ['Content-Type' => 'application/json']));
        $stream->write('{"error":"invalid api key"}');

        $this->expectException(HttpException::class);

        $stream->eof();
    }

    public function testErrorResponseKeepsBodyInException(): void
    {
        $stream = $this->stream();

        $stream->write(new ClientResponse(429, []));
        $stream->write('rate limited');

        try {
            $stream->eof();
            $this->fail('Expected HttpException.');
        } catch (HttpException $e) {
            $this->assertSame(429, $e->response?->statusCode);
            $this->assertSame('rate limited', $e->response?->body);
        }
    }

    protected function stream(): LarmiasStream
    {
        return new LarmiasStream(
            HttpRequest::post('http://localhost/sse', []),
            new FakeClient(),
            new FakeChannel(),
        );
    }
}
