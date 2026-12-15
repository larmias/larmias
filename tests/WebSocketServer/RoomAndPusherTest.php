<?php

declare(strict_types=1);

namespace LarmiasTest\WebSocketServer;

use Larmias\WebSocketServer\Contracts\ConnectionManagerInterface;
use Larmias\WebSocketServer\Contracts\EventInterface;
use Larmias\WebSocketServer\Contracts\PusherInterface;
use Larmias\WebSocketServer\Contracts\RoomInterface;
use Larmias\WebSocketServer\Emitter\Pusher;
use Larmias\WebSocketServer\Message\Event;
use Larmias\WebSocketServer\Room\Memory;
use Larmias\WebSocketServer\Room\Redis as RedisRoom;
use Larmias\WebSocketServer\SidProvider\LocalSidProvider;
use Larmias\WebSocketServer\SocketIO\Parser\Encoder;
use Larmias\WebSocketServer\SocketIO\Socket;
use Larmias\WebSocketServer\SocketIO\SocketIOCollector;
use LarmiasTest\WebSocketServer\Stub\FakeConnection;
use LarmiasTest\WebSocketServer\Stub\FakeRedis;
use LarmiasTest\WebSocketServer\Stub\FakeRedisFactory;
use LarmiasTest\WebSocketServer\Stub\FakeRequest;
use LarmiasTest\WebSocketServer\Stub\NonLocalSidProvider;
use PHPUnit\Framework\Attributes\Group;
use ReflectionProperty;

use function array_keys;
use function end;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class RoomAndPusherTest extends SocketIOTestCase
{
    public function testMemoryRoomStringIsSingleRoomAndEmptyRoomsDeleted(): void
    {
        $room = new Memory();
        $room->join('1', 'a,b');
        self::assertSame(['1'], $room->getClients('a,b'));
        self::assertSame([], $room->getClients('a'));

        $room->join('2', ['room1', 'room2']);
        $room->join('2', 'room1');
        self::assertSame(['2'], $room->getClients('room1'));

        $room->leave('2', 'room1');
        self::assertSame([], $room->getClients('room1'));
        $ref = new ReflectionProperty(Memory::class, 'rooms');
        self::assertArrayNotHasKey('room1', $ref->getValue($room));
        self::assertSame(['2'], $room->getClients('room2'));
    }

    public function testRedisRoomKeysAreNamespacedAndBidirectional(): void
    {
        $redis = new FakeRedis();
        $factory = new FakeRedisFactory($redis);
        $chat = new RedisRoom($factory, '/chat');
        $other = new RedisRoom($factory, '/other');

        $chat->join('sid1', ['room1', 'room2']);
        $other->join('sid2', 'room1');

        self::assertSame(['sid1'], $chat->getClients('room1'));
        self::assertSame(['sid2'], $other->getClients('room1'));
        self::assertSame(['sid1'], array_keys($redis->sets['larmias_ws:/chat:rooms:room1'] ?? []));
        self::assertArrayHasKey('larmias_ws:/chat:fds:sid1', $redis->sets);
        self::assertArrayHasKey('larmias_ws:/other:rooms:room1', $redis->sets);

        $chat->leave('sid1', 'room1');
        self::assertSame([], $chat->getClients('room1'));
        self::assertSame(['room2'], array_keys($redis->sets['larmias_ws:/chat:fds:sid1'] ?? []));
        self::assertSame(['sid1'], $chat->getClients('room2'));

        $chat->leave('sid1', []);
        self::assertSame([], $chat->getClients('room2'));
        self::assertArrayNotHasKey('sid1', $redis->sets['larmias_ws:/chat:fds:sid1'] ?? []);

        $chat->join('sid3', 'a,b');
        self::assertSame(['sid3'], $chat->getClients('a,b'));
        self::assertSame([], $chat->getClients('a'));
    }

    public function testPusherInOnlyUsesRoomsAndToFallsBackToExactLocalSid(): void
    {
        $manager = $this->connectionManager;
        $connections = [];
        foreach ([1, 2, 3] as $id) {
            $connections[$id] = new FakeConnection($id, new FakeRequest());
            $manager->add($connections[$id]);
        }
        $room = new Memory();
        $room->join('1', ['room1']);
        $room->join('2', ['room1']);
        $room->join('2', ['1']);

        $makePusher = fn (): Pusher => new Pusher($manager, new Encoder(), new LocalSidProvider(), $room);

        $makePusher()->in('room1')->push('r');
        self::assertSame(['r'], $connections[1]->sent);
        self::assertSame(['r'], $connections[2]->sent);
        self::assertSame([], $connections[3]->sent);

        $connections[1]->sent = [];
        $connections[2]->sent = [];
        $connections[3]->sent = [];
        $makePusher()->in('1')->push('sid-not-room');
        self::assertSame(['sid-not-room'], $connections[2]->sent);
        self::assertSame([], $connections[1]->sent);

        $connections[1]->sent = [];
        $connections[2]->sent = [];
        $connections[3]->sent = [];
        $makePusher()->to('3')->push('sid');
        self::assertSame(['sid'], $connections[3]->sent);

        $connections[1]->sent = [];
        $makePusher()->to('1abc')->push('bad');
        self::assertSame([], $connections[1]->sent);

        $connections[1]->sent = [];
        $connections[2]->sent = [];
        $makePusher()->to('room1')->except('2')->push('except');
        self::assertSame(['except'], $connections[1]->sent);
        self::assertSame([], $connections[2]->sent);

        $connections[1]->sent = [];
        $connections[2]->sent = [];
        $makePusher()->to('')->push('empty');
        self::assertSame([], $connections[1]->sent);
        self::assertSame([], $connections[2]->sent);
    }

    public function testPusherSkipsNonLocalSidProvider(): void
    {
        $manager = $this->connectionManager;
        $connection = new FakeConnection(1, new FakeRequest());
        $manager->add($connection);
        $room = new Memory();
        $room->join('1', ['room1']);

        $pusher = new Pusher($manager, new Encoder(), new NonLocalSidProvider(), $room);
        $pusher->to('1')->push('a');
        $pusher->in('room1')->push('b');
        self::assertSame([], $connection->sent);
    }

    public function testSocketEmitKeepsNamespace(): void
    {
        $connection = new FakeConnection(1, new FakeRequest());
        $this->connectionManager->add($connection);
        $socket = new Socket(
            $this->connectionManager,
            $this->container,
            SocketIOCollector::getRoom('/chat'),
            new LocalSidProvider(),
            1,
            '/chat'
        );
        $socket->emit('hello', 'world', ['a' => 1]);
        self::assertSame('42/chat,["hello","world",{"a":1}]', end($connection->sent));

        $this->event->on('chatEvent', function (): void {
        }, '/chat');
        $encoded = $this->container->make(Encoder::class)->encode(new Event('chatEvent', ['x'], '/chat'));
        self::assertSame('42/chat,["chatEvent","x"]', $encoded);

        $eventInterface = $this->container->get(EventInterface::class);
        self::assertTrue($eventInterface->hasListen('chatEvent', '/chat'));
        $pusherInterface = $this->container->get(PusherInterface::class);
        self::assertInstanceOf(Pusher::class, $pusherInterface);
        $roomInterface = $this->container->get(RoomInterface::class);
        self::assertInstanceOf(Memory::class, $roomInterface);
        $managerInterface = $this->container->get(ConnectionManagerInterface::class);
        self::assertSame($this->connectionManager, $managerInterface);
    }
}
