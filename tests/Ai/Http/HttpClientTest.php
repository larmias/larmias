<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Http;

use InvalidArgumentException;
use Larmias\Ai\Http\Stream;
use Larmias\Client\Http\Response;
use LarmiasTest\Ai\Fixtures\RecordingHttpClient;
use LarmiasTest\Ai\Fixtures\StubHttpClient;
use NeuronAI\Exceptions\HttpException;
use NeuronAI\HttpClient\HttpRequest;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function fopen;
use function fwrite;
use function rewind;

use PHPUnit\Framework\Attributes\Group;
#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class HttpClientTest extends TestCase
{
    public function testStreamThrowsStatusErrorWithBodyAndHeaders(): void
    {
        $transport = new RecordingHttpClient(
            new Response(429, ['Retry-After' => '3'], ''),
            ['rate limited'],
        );

        try {
            (new StubHttpClient($transport))->stream(HttpRequest::post('http://localhost/sse', []));
            $this->fail('Expected HttpException.');
        } catch (HttpException $e) {
            $this->assertSame(429, $e->response?->statusCode);
            $this->assertSame('rate limited', $e->response?->body);
            $this->assertSame('3', $e->response?->header('Retry-After'));
        }
    }

    public function testStreamReturnsStreamOnSuccessfulResponse(): void
    {
        $transport = new RecordingHttpClient(
            new Response(200, [], ''),
            ["data: {\"ok\":true}\n\n"],
        );

        $stream = (new StubHttpClient($transport))->stream(HttpRequest::post('http://localhost/sse', []));

        $this->assertInstanceOf(Stream::class, $stream);
        $this->assertSame("data: {\"ok\":true}\n", $stream->readLine());
    }

    public function testStreamWrapsTransportFailureAsNetworkError(): void
    {
        $transport = new RecordingHttpClient(new RuntimeException('connect failed'));

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('connect failed');

        (new StubHttpClient($transport))->stream(HttpRequest::post('http://localhost/sse', []));
    }

    public function testStreamRethrowsInvalidArgument(): void
    {
        $transport = new RecordingHttpClient(new InvalidArgumentException('Invalid URL: broken'));

        $this->expectException(InvalidArgumentException::class);

        (new StubHttpClient($transport))->stream(HttpRequest::post('http://localhost/sse', []));
    }

    public function testRequestRethrowsInvalidArgument(): void
    {
        $transport = new RecordingHttpClient(new InvalidArgumentException('Invalid URL: broken'));

        $this->expectException(InvalidArgumentException::class);

        (new StubHttpClient($transport))->request(HttpRequest::get('http://localhost/'));
    }

    public function testRequestWrapsTransportFailureAsNetworkError(): void
    {
        $transport = new RecordingHttpClient(new RuntimeException('connect failed'));

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('connect failed');

        (new StubHttpClient($transport))->request(HttpRequest::get('http://localhost/'));
    }

    public function testMultipartUsesArrayKeyAsFieldName(): void
    {
        $transport = new RecordingHttpClient(new Response(200, [], '{}'));

        (new StubHttpClient($transport))->request(HttpRequest::post('http://localhost/upload', [
            'model' => 'whisper-1',
            'file' => ['contents' => $this->handle('binary'), 'filename' => 'a.mp3'],
        ]));

        $multipart = $transport->sentOptions['multipart'];

        $this->assertSame(['model' => 'whisper-1'], $multipart['form_data']);
        $this->assertSame(['file'], array_keys($multipart['files']));
        $this->assertSame('a.mp3', $multipart['files']['file']['name']);
        $this->assertSame('binary', $multipart['files']['file']['content']);
        $this->assertSame('application/octet-stream', $multipart['files']['file']['type']);
    }

    public function testMultipartKeepsEveryPartAndStringContentsBecomeFile(): void
    {
        $transport = new RecordingHttpClient(new Response(200, [], '{}'));

        (new StubHttpClient($transport))->request(HttpRequest::post('http://localhost/upload', [
            'file' => ['contents' => $this->handle('binary'), 'filename' => 'a.mp3'],
            'image' => ['contents' => 'raw', 'headers' => ['Content-Type' => 'image/png']],
            'prompt' => 'hello',
        ]));

        $multipart = $transport->sentOptions['multipart'];

        $this->assertSame(['prompt' => 'hello'], $multipart['form_data']);
        $this->assertSame(['file', 'image'], array_keys($multipart['files']));
        $this->assertSame('image', $multipart['files']['image']['name']);
        $this->assertSame('raw', $multipart['files']['image']['content']);
        $this->assertSame('image/png', $multipart['files']['image']['type']);
    }

    public function testMultipartAcceptsBareResource(): void
    {
        $transport = new RecordingHttpClient(new Response(200, [], '{}'));

        (new StubHttpClient($transport))->request(HttpRequest::post('http://localhost/upload', [
            'file' => $this->handle('binary'),
        ]));

        $multipart = $transport->sentOptions['multipart'];

        $this->assertSame([], $multipart['form_data']);
        $this->assertSame('binary', $multipart['files']['file']['content']);
        $this->assertNotSame('', $multipart['files']['file']['name']);
    }

    /**
     * @return resource
     */
    protected function handle(string $contents)
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $contents);
        rewind($handle);

        return $handle;
    }
}
