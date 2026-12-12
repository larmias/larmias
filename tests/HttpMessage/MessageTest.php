<?php

declare(strict_types=1);

namespace LarmiasTest\HttpMessage;

use Larmias\Http\Message\Message;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class MessageTest extends TestCase
{
    public function testWithProtocolVersion(): void
    {
        $message = new Message();
        $newMessage = $message->withProtocolVersion('1.0');

        $this->assertEquals('1.1', $message->getProtocolVersion());
        $this->assertEquals('1.0', $newMessage->getProtocolVersion());
        $this->assertNotSame($message, $newMessage);
    }

    public function testGetHeaders(): void
    {
        $message = new Message();
        $this->assertEquals([], $message->getHeaders());

        // Test with headers set
        $message = $this->createMessageWithHeaders();
        $headers = $message->getHeaders();

        $this->assertArrayHasKey('Content-Type', $headers);
        $this->assertArrayHasKey('Authorization', $headers);
        $this->assertEquals(['application/json'], $headers['Content-Type']);
        $this->assertEquals(['Bearer token'], $headers['Authorization']);
    }

    public function testGetHeader(): void
    {
        $message = $this->createMessageWithHeaders();

        $this->assertEquals(['application/json'], $message->getHeader('Content-Type'));
        $this->assertEquals(['application/json'], $message->getHeader('content-type'));
        $this->assertEquals(['Bearer token'], $message->getHeader('Authorization'));
        $this->assertEquals([], $message->getHeader('Non-Existent'));

        // Test with multiple values
        $message = $message->withHeader('Accept', ['application/json', 'text/html']);
        $this->assertEquals(['application/json', 'text/html'], $message->getHeader('Accept'));
    }

    public function testGetHeaderLine(): void
    {
        $message = $this->createMessageWithHeaders();

        $this->assertEquals('application/json', $message->getHeaderLine('Content-Type'));
        $this->assertEquals('Bearer token', $message->getHeaderLine('Authorization'));
        $this->assertEquals('', $message->getHeaderLine('Non-Existent'));

        // Test with multiple values
        $message = $message->withAddedHeader('Accept', 'application/json')
            ->withAddedHeader('Accept', 'text/html');
        $this->assertEquals('application/json, text/html', $message->getHeaderLine('Accept'));
    }

    public function testWithHeader(): void
    {
        $message = new Message();
        $newMessage = $message->withHeader('Content-Type', 'application/json');

        $this->assertEmpty($message->getHeaders());
        $this->assertArrayHasKey('Content-Type', $newMessage->getHeaders());
        $this->assertEquals(['application/json'], $newMessage->getHeader('Content-Type'));

        // Test replacing existing header
        $newMessage2 = $newMessage->withHeader('Content-Type', 'text/html');
        $this->assertEquals(['text/html'], $newMessage2->getHeader('Content-Type'));
    }

    public function testWithHeaderArrayValue(): void
    {
        $message = new Message();
        $newMessage = $message->withHeader('Accept', ['application/json', 'text/html']);

        $this->assertEquals(['application/json', 'text/html'], $newMessage->getHeader('Accept'));
    }

    public function testWithHeaders(): void
    {
        $message = new Message();
        $headers = [
            'Content-Type' => 'application/json',
            'Authorization' => 'Bearer token',
            'Accept' => ['application/json', 'text/html'],
        ];
        $newMessage = $message->withHeaders($headers);

        $this->assertEmpty($message->getHeaders());
        $this->assertEquals(['application/json'], $newMessage->getHeader('Content-Type'));
        $this->assertEquals(['Bearer token'], $newMessage->getHeader('Authorization'));
        $this->assertEquals(['application/json', 'text/html'], $newMessage->getHeader('Accept'));
    }

    public function testWithAddedHeader(): void
    {
        $message = new Message();
        $message = $message->withHeader('Accept', 'application/json');
        $newMessage = $message->withAddedHeader('Accept', 'text/html');

        $this->assertEquals(['application/json'], $message->getHeader('Accept'));
        $this->assertEquals(['application/json', 'text/html'], $newMessage->getHeader('Accept'));

        // Test adding to non-existent header
        $newMessage2 = $message->withAddedHeader('X-Custom', 'value1');
        $this->assertEquals(['value1'], $newMessage2->getHeader('X-Custom'));
    }

    public function testWithAddedHeaderArrayValue(): void
    {
        $message = new Message();
        $message = $message->withHeader('Accept', 'application/json');
        $newMessage = $message->withAddedHeader('Accept', ['text/html', 'text/plain']);

        $this->assertEquals(['application/json', 'text/html', 'text/plain'], $newMessage->getHeader('Accept'));
    }

    public function testWithoutHeader(): void
    {
        $message = $this->createMessageWithHeaders();
        $newMessage = $message->withoutHeader('Content-Type');

        $this->assertTrue($message->hasHeader('Content-Type'));
        $this->assertFalse($newMessage->hasHeader('Content-Type'));
        $this->assertTrue($newMessage->hasHeader('Authorization'));
    }

    private function createMessageWithHeaders(): Message
    {
        $message = new Message();
        return $message
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Authorization', 'Bearer token');
    }
}
