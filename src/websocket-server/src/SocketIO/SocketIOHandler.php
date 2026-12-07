<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer\SocketIO;

use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Contracts\WebSocket\FrameInterface;
use Larmias\Engine\Constants\WebSocket\Opcode;
use Larmias\WebSocketServer\AbstractHandler;
use Larmias\WebSocketServer\Contracts\EventInterface;
use Larmias\WebSocketServer\Contracts\HandlerInterface;
use Larmias\WebSocketServer\Message\Frame;
use Larmias\WebSocketServer\SocketIO\Parser\EnginePacket;
use Larmias\WebSocketServer\SocketIO\Parser\Packet;
use function json_encode;

class SocketIOHandler extends AbstractHandler implements HandlerInterface
{
    /**
     * @var array
     */
    protected array $config = [
        'ping_interval' => 25000,
        'ping_timeout' => 60000,
    ];

    /**
     * @var TimerInterface
     */
    protected TimerInterface $timer;

    /**
     * @var int
     */
    protected int $pingTimeoutTimer;

    /**
     * @var int
     */
    protected int $pingIntervalTimer;

    /**
     * 初始化
     * @param TimerInterface $timer
     * @param ConfigInterface|null $config
     * @return void
     */
    public function initialize(TimerInterface $timer, ?ConfigInterface $config = null): void
    {
        $this->timer = $timer;
        if ($config) {
            $this->config['ping_interval'] = $config->get('websocket.ping_interval', 2500);
            $this->config['ping_timeout'] = $config->get('websocket.ping_timeout', 6000);
        }
        SocketIOCollector::init($this->container);
    }

    /**
     * 处理连接打开
     * @return void
     */
    public function onOpen(): void
    {
        $data = [
            'sid' => $this->getSid(),
            'upgrades' => ['websocket'],
            'pingInterval' => $this->config['ping_interval'],
            'pingTimeout' => $this->config['ping_timeout'],
        ];
        $this->push(EnginePacket::open(json_encode($data)));
        $this->push(EnginePacket::message((string)EnginePacket::OPEN));
        $this->dispatchEventInAllNamespaces(EventInterface::ON_CONNECT);
        $this->resetPingTimeout();
    }

    /**
     * 处理接受消息
     * @param FrameInterface $frame
     * @return void
     */
    public function onMessage(FrameInterface $frame): void
    {
        $data = $frame->getData();
        $enginePacket = EnginePacket::fromString($data);
        switch ($enginePacket->type) {
            case EnginePacket::MESSAGE:
                $this->handleMessage($frame, $enginePacket);
                break;
            case EnginePacket::PING:
                $this->resetPingTimeout();
                $this->push(EnginePacket::pong($enginePacket->data));
                break;
            case EnginePacket::PONG:
                $this->push(EnginePacket::ping());
                break;
            case EnginePacket::CLOSE:
            default:
                $this->close();
                break;
        }
    }

    /**
     * 处理连接关闭
     * @return void
     */
    public function onClose(): void
    {
        if (isset($this->pingTimeoutTimer)) {
            $this->timer->del($this->pingTimeoutTimer);
        }

        if (isset($this->pingIntervalTimer)) {
            $this->timer->del($this->pingIntervalTimer);
        }

        $this->dispatchEventInAllNamespaces(EventInterface::ON_DISCONNECT);
    }

    /**
     * 处理消息
     * @param FrameInterface $frame
     * @param EnginePacket $enginePacket
     * @return void
     */
    protected function handleMessage(FrameInterface $frame, EnginePacket $enginePacket): void
    {
        $packet = Packet::fromString($enginePacket->data);
        switch ($packet->type) {
            case Packet::OPEN:
                $respPacket = Packet::create(Packet::OPEN, [
                    'nsp' => $packet->nsp,
                ]);
                $this->push($respPacket);
                break;
            case Packet::EVENT:
                $event = array_shift($packet->data);
                $data = array_shift($packet->data);
                $result = $this->dispatchEvent($event, $packet->nsp, Frame::from($frame, $data));
                if ($packet->id !== null) {
                    $respPacket = Packet::create(Packet::ACK, [
                        'id' => $packet->id,
                        'nsp' => $packet->nsp,
                        'data' => $result,
                    ]);
                    $this->push($respPacket);
                }
                break;
            case Packet::CLOSE:
            default:
                $this->close();
                break;
        }
    }

    /**
     * 重置超时PING
     * @param int|null $timeout
     * @return void
     */
    protected function resetPingTimeout(?int $timeout = null): void
    {
        if (is_null($timeout)) {
            $timeout = $this->config['ping_interval'] + $this->config['ping_timeout'];
        }

        if (isset($this->pingTimeoutTimer)) {
            $this->timer->del($this->pingTimeoutTimer);
        }

        $this->pingTimeoutTimer = $this->timer->after($timeout, function () {
            $this->close();
        });
    }

    /*
     * 创建socket
     */
    protected function makeSocket(int $id, string $nsp = '/'): Socket
    {
        $params = [
            'id' => $id,
            'nsp' => $nsp,
            'room' => SocketIOCollector::getRoom($nsp),
        ];
        return $this->container->make(Socket::class, $params, true);
    }

    /**
     * 触发事件
     * @param string $event
     * @param string $nsp
     * @param FrameInterface $frame
     * @return mixed
     */
    public function dispatchEvent(string $event, string $nsp, FrameInterface $frame): mixed
    {
        if ($event == EventInterface::ON_CONNECT) {
            SocketIOCollector::join($nsp, $this->getSid());
        } else if ($event == EventInterface::ON_DISCONNECT) {
            SocketIOCollector::leave($nsp, $this->getSid());
        }

        $data = (array)$frame->getData();
        return $this->dispatch($frame, function () use ($event, $nsp, $data) {
            array_unshift($data, $this->makeSocket($this->id, $nsp));
            return $this->event->trigger($event, $nsp, ...$data);
        });
    }

    /**
     * 触发全部事件
     * @param string $event
     * @return void
     */
    protected function dispatchEventInAllNamespaces(string $event): void
    {
        $namespaces = $this->event->namespaces();
        foreach ($namespaces as $namespace) {
            $this->dispatchEvent($event, $namespace, Frame::make($this->id, opcode: match ($event) {
                EventInterface::ON_CONNECT => Opcode::CONTINUATION,
                EventInterface::ON_DISCONNECT => Opcode::CLOSE,
                default => Opcode::TEXT,
            }));
        }
    }
}