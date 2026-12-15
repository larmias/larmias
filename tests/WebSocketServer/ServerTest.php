<?php

declare(strict_types=1);

namespace LarmiasTest\WebSocketServer;

use Larmias\WebSocketServer\Contracts\HandlerInterface;
use Larmias\WebSocketServer\HandlerManager;
use Larmias\WebSocketServer\Message\Frame;
use Larmias\WebSocketServer\Server;
use LarmiasTest\WebSocketServer\Stub\FakeConnection;
use LarmiasTest\WebSocketServer\Stub\FakeRequest;
use LarmiasTest\WebSocketServer\Stub\RecordingHandler;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Throwable;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ServerTest extends SocketIOTestCase
{
    public function testOpenAndCloseDeregisterStateOnce(): void
    {
        [$server, $handlerManager] = $this->makeRecordingServer();
        $connection = new FakeConnection(10, new FakeRequest());

        $server->onOpen($connection);
        $handler = $handlerManager->get(10);
        self::assertInstanceOf(RecordingHandler::class, $handler);
        self::assertSame(1, $handler->openCount);
        self::assertSame(1, $this->connectionManager->count());

        $server->onMessage($connection, Frame::make(10, 'x'));
        self::assertSame(1, $handler->messageCount);

        $server->onClose($connection);
        self::assertSame(1, $handler->closeCount);
        self::assertSame(0, $this->connectionManager->count());
        self::assertNull($handlerManager->get(10));

        $server->onClose($connection);
        self::assertSame(1, $handler->closeCount);
        self::assertSame(0, $this->connectionManager->count());
    }

    public function testOpenFailureCleansUpConnectionAndHandler(): void
    {
        $this->connectionManager->remove(1);
        $this->container->bind(HandlerInterface::class, function (int $id): HandlerInterface {
            $handler = new RecordingHandler($id);
            $handler->throwOnOpen = new RuntimeException('open boom');
            return $handler;
        });
        $handlerManager = new HandlerManager($this->container);
        $server = new Server($this->container, $this->connectionManager, $handlerManager);
        $connection = new FakeConnection(11, new FakeRequest());

        try {
            $server->onOpen($connection);
            self::fail('Expected open exception');
        } catch (RuntimeException) {
        }

        self::assertSame(0, $this->connectionManager->count());
        self::assertNull($handlerManager->get(11));
        self::assertTrue($connection->closed);
    }

    public function testCloseCallbackExceptionStillDeregisters(): void
    {
        [$server, $handlerManager] = $this->makeRecordingServer();
        $connection = new FakeConnection(12, new FakeRequest());
        $server->onOpen($connection);
        $handler = $handlerManager->get(12);
        self::assertInstanceOf(RecordingHandler::class, $handler);
        $handler->throwOnClose = new RuntimeException('close boom');

        try {
            $server->onClose($connection);
            self::fail('Expected close exception');
        } catch (Throwable $e) {
            self::assertSame('close boom', $e->getMessage());
        }

        self::assertSame(0, $this->connectionManager->count());
        self::assertNull($handlerManager->get(12));
        self::assertSame(1, $handler->closeCount);

        $server->onClose($connection);
        self::assertSame(1, $handler->closeCount);
    }

    protected function makeRecordingServer(): array
    {
        $this->connectionManager->remove(1);
        $this->container->bind(HandlerInterface::class, RecordingHandler::class);
        $handlerManager = new HandlerManager($this->container);
        $server = new Server($this->container, $this->connectionManager, $handlerManager);
        return [$server, $handlerManager];
    }
}
