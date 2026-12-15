<?php

declare(strict_types=1);

namespace LarmiasTest\WebSocketServer;

use Larmias\WebSocketServer\Message\Event;
use Larmias\WebSocketServer\Message\Frame;
use Larmias\WebSocketServer\SocketIO\Parser\Encoder;
use Larmias\WebSocketServer\SocketIO\Parser\EnginePacket;
use Larmias\WebSocketServer\SocketIO\Parser\Packet;
use Larmias\WebSocketServer\SocketIO\Parser\ProtocolException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class PacketParserTest extends TestCase
{
    public function testEnginePacketParsing(): void
    {
        $packet = EnginePacket::fromString('4hello');
        self::assertSame(EnginePacket::MESSAGE, $packet->type);
        self::assertSame('hello', $packet->data);

        $ping = EnginePacket::fromString('2');
        self::assertSame(EnginePacket::PING, $ping->type);
        self::assertSame('', $ping->data);
        self::assertSame('2', $ping->toString());
    }

    public function testInvalidEnginePacketThrows(): void
    {
        foreach (['', '9x', 'ahello'] as $raw) {
            try {
                EnginePacket::fromString($raw);
                self::fail('Expected ProtocolException for ' . $raw);
            } catch (ProtocolException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testPacketParsingNamespaceIdAndData(): void
    {
        $packet = Packet::fromString('2/chat,12["message",null,{"a":1},[1,2]]');
        self::assertSame(Packet::EVENT, $packet->type);
        self::assertSame('/chat', $packet->nsp);
        self::assertSame(12, $packet->id);
        self::assertSame(['message', null, ['a' => 1], [1, 2]], $packet->data);
    }

    public function testPacketToStringKeepsNamespace(): void
    {
        $event = Packet::create(Packet::EVENT, ['nsp' => '/chat', 'data' => ['hello', 'world']]);
        self::assertSame('2/chat,["hello","world"]', $event->toString());

        $ack = Packet::create(Packet::ACK, ['id' => 7, 'nsp' => '/chat', 'data' => ['ok']]);
        self::assertSame('3/chat,7["ok"]', $ack->toString());

        $root = Packet::create(Packet::OPEN, ['data' => ['sid' => '1']]);
        self::assertSame('0{"sid":"1"}', $root->toString());
    }

    public function testInvalidPacketStructuresThrow(): void
    {
        $cases = [
            '',
            '9bad',
            '5["binary"]',
            '6["binary"]',
            '2["unterminated"',
            '2{"event":"x"}',
            '2[]',
            '2[1,"x"]',
            '3["ok"]',
            '312{"a":1}',
            '01',
        ];
        foreach ($cases as $raw) {
            try {
                Packet::fromString($raw);
                self::fail('Expected ProtocolException for ' . $raw);
            } catch (ProtocolException $e) {
                self::assertNotSame('', $e->getMessage(), $raw);
            }
        }
    }

    public function testAckPacketValidationAndDefaults(): void
    {
        $ack = Packet::fromString('312["ok",1]');
        self::assertSame(12, $ack->id);
        self::assertSame(['ok', 1], $ack->data);

        $emptyAck = Packet::fromString('312');
        self::assertSame(12, $emptyAck->id);
        self::assertSame([], $emptyAck->data);
    }

    public function testEncoderKeepsNamespaceAndArgs(): void
    {
        $encoder = new Encoder();
        $encoded = $encoder->encode(new Event('message', ['hello', ['a' => 1], null], '/chat'));
        self::assertSame('42/chat,["message","hello",{"a":1},null]', $encoded);

        $frame = Frame::make(1, 'data');
        self::assertSame('data', $frame->getData());
    }
}
