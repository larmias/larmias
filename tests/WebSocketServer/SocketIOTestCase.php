<?php

declare(strict_types=1);

namespace LarmiasTest\WebSocketServer;

use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Dispatcher\DispatcherFactoryInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Di\Container;
use Larmias\Dispatcher\DispatcherFactory;
use Larmias\WebSocketServer\ConnectionManager;
use Larmias\WebSocketServer\Contracts\ConnectionManagerInterface;
use Larmias\WebSocketServer\Contracts\EncoderInterface;
use Larmias\WebSocketServer\Contracts\EventInterface;
use Larmias\WebSocketServer\Contracts\HandlerInterface;
use Larmias\WebSocketServer\Contracts\PusherInterface;
use Larmias\WebSocketServer\Contracts\RoomInterface;
use Larmias\WebSocketServer\Contracts\SidProviderInterface;
use Larmias\WebSocketServer\Emitter\Pusher;
use Larmias\WebSocketServer\Event;
use Larmias\WebSocketServer\Room\Memory;
use Larmias\WebSocketServer\SidProvider\LocalSidProvider;
use Larmias\WebSocketServer\SocketIO\Parser\Encoder;
use Larmias\WebSocketServer\SocketIO\SocketIOCollector;
use Larmias\WebSocketServer\SocketIO\SocketIOHandler;
use LarmiasTest\TestCase;
use LarmiasTest\WebSocketServer\Stub\FakeConfig;
use LarmiasTest\WebSocketServer\Stub\FakeConnection;
use LarmiasTest\WebSocketServer\Stub\FakeRequest;
use LarmiasTest\WebSocketServer\Stub\FakeTimer;

abstract class SocketIOTestCase extends TestCase
{
    protected Container $container;

    protected FakeTimer $timer;

    protected FakeConfig $config;

    protected ConnectionManager $connectionManager;

    protected Event $event;

    protected FakeConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        SocketIOCollector::reset();

        $this->container = new Container();
        $this->timer = new FakeTimer();
        $this->config = new FakeConfig();
        $this->container->bind([
            ContainerInterface::class => $this->container,
            ConfigInterface::class => $this->config,
            TimerInterface::class => $this->timer,
            DispatcherFactoryInterface::class => DispatcherFactory::class,
            ConnectionManagerInterface::class => ConnectionManager::class,
            RoomInterface::class => Memory::class,
            PusherInterface::class => Pusher::class,
            EventInterface::class => Event::class,
            SidProviderInterface::class => LocalSidProvider::class,
            EncoderInterface::class => Encoder::class,
            HandlerInterface::class => SocketIOHandler::class,
        ]);

        $this->connectionManager = $this->container->get(ConnectionManagerInterface::class);
        $this->event = $this->container->get(EventInterface::class);
        SocketIOCollector::init($this->container);
        $this->connection = new FakeConnection(1, new FakeRequest());
        $this->connectionManager->add($this->connection);
    }

    protected function tearDown(): void
    {
        SocketIOCollector::reset();
        parent::tearDown();
    }

    protected function setWebsocketConfig(array $values): void
    {
        foreach ($values as $key => $value) {
            $this->config->set('websocket.' . $key, $value);
        }
    }

    protected function makeHandler(int $id = 1, array $query = []): SocketIOHandler
    {
        $this->connection = new FakeConnection($id, new FakeRequest($query));
        $this->connectionManager->add($this->connection);
        return $this->container->make(SocketIOHandler::class, ['id' => $id], true);
    }
}
