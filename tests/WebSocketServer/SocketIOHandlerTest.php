<?php

declare(strict_types=1);

namespace LarmiasTest\WebSocketServer;

use Larmias\WebSocketServer\Contracts\EventInterface;
use Larmias\WebSocketServer\Message\Frame;
use Larmias\WebSocketServer\Room\Memory;
use Larmias\WebSocketServer\SocketIO\Socket;
use Larmias\WebSocketServer\SocketIO\SocketIOCollector;
use PHPUnit\Framework\Attributes\Group;
use ReflectionProperty;
use RuntimeException;
use Throwable;

use function array_diff;
use function array_values;
use function end;
use function implode;
use function json_decode;
use function substr;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class SocketIOHandlerTest extends SocketIOTestCase
{
    public function testEio4HandshakeDefaultsAndNamespaceConnect(): void
    {
        $connected = [];
        $this->event->on(EventInterface::ON_CONNECT, function (Socket $socket) use (&$connected): void {
            $connected[] = $socket->getNamespace();
        }, '/');

        $handler = $this->makeHandler();
        $handler->onOpen();

        self::assertCount(1, $this->connection->sent);
        $handshake = json_decode(substr($this->connection->sent[0], 1), true);
        self::assertSame([
            'sid' => '1',
            'upgrades' => [],
            'pingInterval' => 2500,
            'pingTimeout' => 6000,
            'maxPayload' => 1000000,
        ], $handshake);
        self::assertSame([], $connected);

        $ids = $this->timer->activeIds();
        self::assertCount(1, $ids);
        self::assertSame(2500, $this->timer->duration($ids[0]));
        self::assertTrue($this->timer->isInterval($ids[0]));

        $handler->onMessage(Frame::make(1, '40'));
        self::assertSame(['/'], $connected);
        self::assertSame('40{"sid":"1"}', $this->connection->sent[1]);

        $handler->onClose();
        self::assertSame(0, $this->timer->activeCount());
    }

    public function testEio4HeartbeatPingPongTimeoutAndIdempotentClose(): void
    {
        $handler = $this->makeHandler();
        $handler->onOpen();

        $tickIds = $this->timer->activeIds();
        self::assertCount(1, $tickIds);
        $this->timer->fire($tickIds[0]);

        self::assertSame('2', $this->connection->sent[1]);
        $timeoutIds = array_values(array_diff($this->timer->activeIds(), $tickIds));
        self::assertCount(1, $timeoutIds);
        self::assertSame(6000, $this->timer->duration($timeoutIds[0]));

        $handler->onMessage(Frame::make(1, '3'));
        self::assertNull($this->timer->duration($timeoutIds[0]));

        $this->timer->fire($tickIds[0]);
        self::assertSame('2', $this->connection->sent[2]);
        $timeoutIds = array_values(array_diff($this->timer->activeIds(), $tickIds));
        self::assertCount(1, $timeoutIds);
        $this->timer->fire($timeoutIds[0]);

        self::assertTrue($this->connection->closed);
        self::assertSame(1, $this->connection->closeCount);
        self::assertSame(0, $this->timer->activeCount());

        self::assertTrue($handler->close());
        self::assertSame(1, $this->connection->closeCount);

        $handler->onClose();
        $handler->onClose();
        self::assertSame(0, $this->timer->activeCount());
    }

    public function testEio3CompatibilityMode(): void
    {
        $this->setWebsocketConfig(['allow_eio3' => true]);
        $connected = [];
        $this->event->on(EventInterface::ON_CONNECT, function (Socket $socket) use (&$connected): void {
            $connected[] = $socket->getNamespace();
        }, '/');

        $handler = $this->makeHandler(1, ['EIO' => '3']);
        $handler->onOpen();

        self::assertStringStartsWith('0', $this->connection->sent[0]);
        $handshake = json_decode(substr($this->connection->sent[0], 1), true);
        self::assertSame('1', $handshake['sid']);
        self::assertSame(['websocket'], $handshake['upgrades']);
        self::assertSame(2500, $handshake['pingInterval']);
        self::assertSame(6000, $handshake['pingTimeout']);
        self::assertArrayNotHasKey('maxPayload', $handshake);
        self::assertSame('40', $this->connection->sent[1]);
        self::assertSame(['/'], $connected);

        $ids = $this->timer->activeIds();
        self::assertCount(1, $ids);
        self::assertSame(8500, $this->timer->duration($ids[0]));
        self::assertFalse($this->timer->isInterval($ids[0]));

        $handler->onMessage(Frame::make(1, '2'));
        self::assertSame('3', $this->connection->sent[2]);
        self::assertCount(1, $this->timer->activeIds());

        $handler->onClose();
        self::assertSame(0, $this->timer->activeCount());
    }

    public function testEio3RejectedWhenDisabled(): void
    {
        $connected = 0;
        $this->event->on(EventInterface::ON_CONNECT, function () use (&$connected): void {
            ++$connected;
        }, '/');

        $handler = $this->makeHandler(1, ['EIO' => '3']);
        $handler->onOpen();

        self::assertSame(['1'], $this->connection->sent);
        self::assertTrue($this->connection->closed);
        self::assertSame(0, $connected);
        self::assertSame(0, $this->timer->activeCount());
    }

    public function testCustomConfigValues(): void
    {
        $this->setWebsocketConfig([
            'ping_interval' => 1000,
            'ping_timeout' => 2000,
            'max_payload' => 500,
        ]);
        $handler = $this->makeHandler();
        $handler->onOpen();
        $handshake = json_decode(substr($this->connection->sent[0], 1), true);
        self::assertSame(1000, $handshake['pingInterval']);
        self::assertSame(2000, $handshake['pingTimeout']);
        self::assertSame(500, $handshake['maxPayload']);
    }

    public function testNamespaceStateConnectErrorsAndDisconnect(): void
    {
        $log = [];
        $this->event->on(EventInterface::ON_CONNECT, function (Socket $socket) use (&$log): void {
            $log[] = 'connect:' . $socket->getNamespace();
        }, '/');
        $this->event->on(EventInterface::ON_DISCONNECT, function (Socket $socket) use (&$log): void {
            $log[] = 'disconnect:' . $socket->getNamespace();
        }, '/');
        $this->event->on('echo', function (Socket $socket, mixed $data) use (&$log): void {
            $log[] = 'root:' . $data;
        }, '/');
        $this->event->on(EventInterface::ON_CONNECT, function (Socket $socket) use (&$log): void {
            $log[] = 'connect:' . $socket->getNamespace();
        }, '/chat');
        $this->event->on(EventInterface::ON_DISCONNECT, function (Socket $socket) use (&$log): void {
            $log[] = 'disconnect:' . $socket->getNamespace();
        }, '/chat');
        $this->event->on('echo', function (Socket $socket, mixed $data) use (&$log): void {
            $log[] = 'chat:' . $data;
        }, '/chat');

        $handler = $this->makeHandler();
        $handler->onOpen();
        $handler->onMessage(Frame::make(1, '40'));
        $handler->onMessage(Frame::make(1, '40/chat,'));

        self::assertSame(['connect:/', 'connect:/chat'], $log);
        self::assertSame('40{"sid":"1"}', $this->connection->sent[1]);
        self::assertSame('40/chat,{"sid":"1"}', $this->connection->sent[2]);

        $handler->onMessage(Frame::make(1, '42["echo","root"]'));
        $handler->onMessage(Frame::make(1, '42/chat,["echo","chat"]'));
        self::assertSame(['connect:/', 'connect:/chat', 'root:root', 'chat:chat'], $log);

        $handler->onMessage(Frame::make(1, '41/chat,'));
        self::assertSame(['connect:/', 'connect:/chat', 'root:root', 'chat:chat', 'disconnect:/chat'], $log);
        self::assertFalse($this->connection->closed);

        $handler->onMessage(Frame::make(1, '42/chat,["echo","again"]'));
        self::assertSame(['connect:/', 'connect:/chat', 'root:root', 'chat:chat', 'disconnect:/chat'], $log);

        $handler->onMessage(Frame::make(1, '42["echo","root2"]'));
        self::assertSame(['connect:/', 'connect:/chat', 'root:root', 'chat:chat', 'disconnect:/chat', 'root:root2'], $log);

        $handler->onMessage(Frame::make(1, '40/unknown,'));
        self::assertStringContainsString('44/unknown,{"message":"Invalid namespace"}', implode("\n", $this->connection->sent));
        self::assertFalse($this->connection->closed);

        $handler->onMessage(Frame::make(1, '42/unknown,["echo","x"]'));
        self::assertFalse($this->connection->closed);
    }

    public function testEventArgumentsPreserveBoundaries(): void
    {
        $captured = [];
        $this->event->on('multi', function (Socket $socket, mixed $a, mixed $b, mixed $c, mixed $d) use (&$captured): void {
            $captured = [$a, $b, $c, $d];
        }, '/');
        $this->event->on('single', function (Socket $socket, mixed $data) use (&$captured): void {
            $captured = [$data];
        }, '/');
        $this->event->on('multiCompat', function (Socket $socket, mixed $data) use (&$captured): void {
            $captured = [$data];
        }, '/');

        $handler = $this->makeHandler();
        $handler->onOpen();
        $handler->onMessage(Frame::make(1, '40'));

        $handler->onMessage(Frame::make(1, '42["multi","a",null,{"x":1},[1,2]]'));
        self::assertSame(['a', null, ['x' => 1], [1, 2]], $captured);

        $handler->onMessage(Frame::make(1, '42["single",{"user":"u1","tags":[1,2]}]'));
        self::assertSame([['user' => 'u1', 'tags' => [1, 2]]], $captured);

        $handler->onMessage(Frame::make(1, '42["multiCompat","first","second"]'));
        self::assertSame(['first'], $captured);
    }

    public function testAckEncodingPreservesIdNamespaceAndNormalizesData(): void
    {
        $returns = [
            'scalar' => 'ok',
            'null' => null,
            'list' => ['a', 1],
            'assoc' => ['a' => 1],
        ];
        foreach ($returns as $name => $value) {
            $this->event->on($name, function () use ($value): mixed {
                return $value;
            }, '/');
            $this->event->on($name, function () use ($value): mixed {
                return $value;
            }, '/chat');
        }

        $handler = $this->makeHandler();
        $handler->onOpen();
        $handler->onMessage(Frame::make(1, '40'));
        $handler->onMessage(Frame::make(1, '40/chat,'));

        $handler->onMessage(Frame::make(1, '4212["scalar","x"]'));
        self::assertSame('4312["ok"]', end($this->connection->sent));

        $handler->onMessage(Frame::make(1, '4213["null"]'));
        self::assertSame('4313[]', end($this->connection->sent));

        $handler->onMessage(Frame::make(1, '4214["list"]'));
        self::assertSame('4314["a",1]', end($this->connection->sent));

        $handler->onMessage(Frame::make(1, '4215["assoc"]'));
        self::assertSame('4315[{"a":1}]', end($this->connection->sent));

        $handler->onMessage(Frame::make(1, '42/chat,12["scalar"]'));
        self::assertSame('43/chat,12["ok"]', end($this->connection->sent));
    }

    public function testProtocolErrorsUseConnectErrorAndClose(): void
    {
        foreach (['x', '45["ev"]', '42['] as $raw) {
            $this->setUp();
            $handler = $this->makeHandler();
            $handler->onOpen();
            $handler->onMessage(Frame::make(1, $raw));

            self::assertTrue($this->connection->closed, $raw);
            self::assertStringContainsString('44{"message":', end($this->connection->sent), $raw);
            self::assertSame(0, $this->timer->activeCount(), $raw);
        }
    }

    public function testRoomsCleanedOnNamespaceDisconnectAndClose(): void
    {
        $this->event->on(EventInterface::ON_CONNECT, function (Socket $socket): void {
            $socket->join(['room1', 'room2']);
        }, '/');
        $this->event->on(EventInterface::ON_CONNECT, function (Socket $socket): void {
            $socket->join('room1');
        }, '/chat');

        $handler = $this->makeHandler();
        $handler->onOpen();
        $handler->onMessage(Frame::make(1, '40'));
        $handler->onMessage(Frame::make(1, '40/chat,'));

        $rootRoom = SocketIOCollector::getRoom('/');
        $chatRoom = SocketIOCollector::getRoom('/chat');
        self::assertSame(['1'], $rootRoom->getClients('room1'));
        self::assertSame(['1'], $rootRoom->getClients('room2'));
        self::assertSame(['1'], $chatRoom->getClients('room1'));

        $handler->onMessage(Frame::make(1, '41/chat,'));
        self::assertSame([], $chatRoom->getClients('room1'));
        self::assertSame([], $chatRoom->getClients('1'));
        self::assertSame(['1'], $rootRoom->getClients('room1'));

        $handler->onClose();
        self::assertSame([], $rootRoom->getClients('room1'));
        self::assertSame([], $rootRoom->getClients('room2'));
        self::assertSame([], $rootRoom->getClients('1'));

        $ref = new ReflectionProperty(Memory::class, 'rooms');
        self::assertSame([], $ref->getValue($rootRoom));
        self::assertSame([], $ref->getValue($chatRoom));
    }

    public function testDisconnectCallbackExceptionDoesNotBreakCleanup(): void
    {
        $calls = [];
        foreach (['/', '/chat'] as $nsp) {
            $this->event->on(EventInterface::ON_CONNECT, function (Socket $socket): void {
                $socket->join('room1');
            }, $nsp);
            $this->event->on(EventInterface::ON_DISCONNECT, function () use (&$calls, $nsp): void {
                $calls[] = $nsp;
                if ($nsp === '/') {
                    throw new RuntimeException('disconnect boom');
                }
            }, $nsp);
        }

        $handler = $this->makeHandler();
        $handler->onOpen();
        $handler->onMessage(Frame::make(1, '40'));
        $handler->onMessage(Frame::make(1, '40/chat,'));

        try {
            $handler->onClose();
            self::fail('Expected disconnect exception to propagate after cleanup');
        } catch (Throwable $e) {
            self::assertSame('disconnect boom', $e->getMessage());
        }

        self::assertSame(['/', '/chat'], $calls);
        self::assertSame([], SocketIOCollector::getRoom('/')->getClients('room1'));
        self::assertSame([], SocketIOCollector::getRoom('/chat')->getClients('room1'));
        self::assertSame(0, $this->timer->activeCount());
    }
}
