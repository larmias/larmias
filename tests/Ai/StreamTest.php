<?php

declare(strict_types=1);

namespace LarmiasTest\Ai;

use Larmias\Ai\Http\Stream;
use Larmias\Client\Constants;
use Larmias\Client\Http\SseEvent;
use Larmias\Client\HttpClient;
use LarmiasTest\Ai\Fixtures\AliveClient;
use LarmiasTest\Ai\Fixtures\FakeChannel;
use LarmiasTest\Ai\Fixtures\FakeClient;
use NeuronAI\Exceptions\HttpException;
use NeuronAI\HttpClient\HttpRequest;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

use function microtime;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class StreamTest extends TestCase
{
    public function testSseEventIsRewrittenAsDataLine(): void
    {
        $stream = $this->stream();

        $stream->write((new SseEvent())->setData('{"choices":[]}'));

        $this->assertSame("data: {\"choices\":[]}\n", $stream->readLine());
        $this->assertSame("\n", $stream->readLine());
        $this->assertTrue($stream->eof());
    }

    public function testSseEventKeepsEveryFieldAndPrefixesEachDataLine(): void
    {
        $stream = $this->stream();

        $stream->write(
            (new SseEvent())
                ->setId('evt-1')
                ->setEvent('delta')
                ->setData("first\nsecond")
                ->setRetry(1500)
        );

        $this->assertSame("id: evt-1\n", $stream->readLine());
        $this->assertSame("event: delta\n", $stream->readLine());
        $this->assertSame("data: first\n", $stream->readLine());
        $this->assertSame("data: second\n", $stream->readLine());
        $this->assertSame("retry: 1500\n", $stream->readLine());
        $this->assertSame("\n", $stream->readLine());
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
        $process = new Process([PHP_BINARY, __DIR__ . '/fixtures/split_line.php']);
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

    public function testDrainReturnsEverythingBuffered(): void
    {
        $stream = $this->stream();

        $stream->write('rate limited');

        $this->assertSame('rate limited', $stream->drain());
        $this->assertTrue($stream->eof());
    }

    public function testTransportErrorIsThrownWhenStreamEnds(): void
    {
        $client = new FakeClient();
        $stream = $this->stream($client);

        $client->fireEvent(Constants::EVENT_ERROR, new RuntimeException('Truncated HTTP response'));

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Truncated HTTP response');

        $stream->eof();
    }

    public function testDeadlineIsEnforcedWhileTransportIsAlive(): void
    {
        $stream = $this->stream(new AliveClient(), microtime(true) - 1.0);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('The response stream timed out');

        $stream->eof();
    }

    public function testStreamEndWinsOverElapsedDeadline(): void
    {
        $stream = $this->stream(deadline: microtime(true) - 1.0);

        $this->assertTrue($stream->eof());
    }

    protected function stream(?HttpClient $client = null, float $deadline = 0.0): Stream
    {
        return new Stream(
            HttpRequest::post('http://localhost/sse', []),
            $client ?? new FakeClient(),
            new FakeChannel(),
            $deadline,
        );
    }
}
