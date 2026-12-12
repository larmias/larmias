<?php

declare(strict_types=1);

namespace LarmiasTest\AsyncQueue\Unit;

use Larmias\AsyncQueue\Exceptions\QueueException;
use Larmias\AsyncQueue\Message\Message;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class MessageTest extends TestCase
{
    public function testDefaults(): void
    {
        $message = new Message('Handler');

        $this->assertSame('Handler', $message->getHandler());
        $this->assertSame([], $message->getData());
        $this->assertSame('', $message->getMessageId());
        $this->assertSame(0, $message->getAttempts());
        $this->assertSame(0, $message->getMaxAttempts());
        $this->assertNull($message->getQueue());
    }

    public function testSetters(): void
    {
        $message = new Message('Handler');
        $message->setHandler('Other')
            ->setData(['id' => 1])
            ->setMessageId('abc')
            ->setAttempts(2)
            ->setMaxAttempts(5)
            ->setQueue('emails');

        $this->assertSame('Other', $message->getHandler());
        $this->assertSame(['id' => 1], $message->getData());
        $this->assertSame('abc', $message->getMessageId());
        $this->assertSame(2, $message->getAttempts());
        $this->assertSame(5, $message->getMaxAttempts());
        $this->assertSame('emails', $message->getQueue());
    }

    public function testSerializeRoundTrip(): void
    {
        $message = new Message('Handler', ['id' => 1], 'abc', 2, 5, 'emails');
        /** @var Message $restored */
        $restored = unserialize(serialize($message));

        $this->assertInstanceOf(Message::class, $restored);
        $this->assertSame('abc', $restored->getMessageId());
        $this->assertSame('Handler', $restored->getHandler());
        $this->assertSame(['id' => 1], $restored->getData());
        $this->assertSame(2, $restored->getAttempts());
        $this->assertSame(5, $restored->getMaxAttempts());
        $this->assertSame('emails', $restored->getQueue());
    }

    public function testLegacySerializablePayload(): void
    {
        $message = new Message('Handler', ['id' => 1], 'abc', 2, 5, 'emails');
        $payload = $message->serialize();

        $restored = new Message('Other');
        $restored->unserialize($payload);

        $this->assertSame('abc', $restored->getMessageId());
        $this->assertSame('Handler', $restored->getHandler());
        $this->assertSame(['id' => 1], $restored->getData());
        $this->assertSame(2, $restored->getAttempts());
        $this->assertSame(5, $restored->getMaxAttempts());
        $this->assertSame('emails', $restored->getQueue());
    }

    public function testMakeGeneratesUniqueMessageId(): void
    {
        $first = Message::make('Handler');
        $second = Message::make('Handler');

        $this->assertNotEmpty($first->getMessageId());
        $this->assertNotEmpty($second->getMessageId());
        $this->assertNotSame($first->getMessageId(), $second->getMessageId());
    }

    public function testUnserializeInvalidPayloadThrows(): void
    {
        $message = new Message('Handler', ['id' => 1]);

        $this->expectException(QueueException::class);
        $message->unserialize(serialize('not-an-array'));
    }
}
