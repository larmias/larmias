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
use Larmias\WebSocketServer\SocketIO\Parser\ProtocolException;
use Throwable;

use function array_diff_key;
use function array_is_list;
use function array_keys;
use function array_shift;
use function array_unshift;
use function array_values;
use function in_array;
use function is_array;
use function is_string;
use function json_encode;

class SocketIOHandler extends AbstractHandler implements HandlerInterface
{
    protected array $config = [
        'ping_interval' => 2500,
        'ping_timeout' => 6000,
        'max_payload' => 1000000,
        'allow_eio3' => false,
    ];

    protected TimerInterface $timer;

    protected ?int $pingTimeoutTimer = null;

    protected ?int $pingIntervalTimer = null;

    protected int $eio = 4;

    protected bool $closed = false;

    protected bool $cleaned = false;

    /**
     * 当前连接已加入的命名空间.
     * @var array<string, bool>
     */
    protected array $namespaces = [];

    /**
     * 初始化.
     */
    public function initialize(TimerInterface $timer, ?ConfigInterface $config = null): void
    {
        $this->timer = $timer;
        if ($config) {
            $this->config['ping_interval'] = (int) $config->get('websocket.ping_interval', 2500);
            $this->config['ping_timeout'] = (int) $config->get('websocket.ping_timeout', 6000);
            $this->config['max_payload'] = (int) $config->get('websocket.max_payload', 1000000);
            $this->config['allow_eio3'] = (bool) $config->get('websocket.allow_eio3', false);
        }
        SocketIOCollector::init($this->container);
    }

    /**
     * 处理连接打开
     */
    public function onOpen(): void
    {
        $request = $this->getConnection()->getRequest();
        $rawEio = $request->query('EIO', 4);
        $eio = ($rawEio === null || $rawEio === '') ? 4 : (int) $rawEio;
        if ($eio === 3) {
            if (! $this->config['allow_eio3']) {
                $this->rejectEngineIo3();
                return;
            }
            $this->eio = 3;
        } else {
            $this->eio = 4;
        }

        if ($this->eio === 3) {
            $data = [
                'sid' => $this->getSid(),
                'upgrades' => ['websocket'],
                'pingInterval' => $this->config['ping_interval'],
                'pingTimeout' => $this->config['ping_timeout'],
            ];
            $this->push(EnginePacket::open((string) json_encode($data)));
            $this->push(EnginePacket::message((string) EnginePacket::OPEN));
            $this->connectNamespace('/', false);
            $this->resetPingTimeout($this->config['ping_interval'] + $this->config['ping_timeout']);
            return;
        }

        $data = [
            'sid' => $this->getSid(),
            'upgrades' => [],
            'pingInterval' => $this->config['ping_interval'],
            'pingTimeout' => $this->config['ping_timeout'],
            'maxPayload' => $this->config['max_payload'],
        ];
        $this->push(EnginePacket::open((string) json_encode($data)));
        $this->startPingInterval();
    }

    /**
     * 处理接受消息.
     */
    public function onMessage(FrameInterface $frame): void
    {
        if ($this->closed) {
            return;
        }

        $data = $frame->getData();
        if (! is_string($data) || $data === '') {
            $this->protocolError('Invalid engine.io frame payload.');
            return;
        }

        try {
            $enginePacket = EnginePacket::fromString($data);
        } catch (ProtocolException $e) {
            $this->protocolError($e->getMessage());
            return;
        }

        switch ($enginePacket->type) {
            case EnginePacket::MESSAGE:
                $this->handleMessage($frame, $enginePacket);
                break;
            case EnginePacket::PING:
                if ($this->eio === 3) {
                    $this->resetPingTimeout($this->config['ping_interval'] + $this->config['ping_timeout']);
                }
                $this->push(EnginePacket::pong($enginePacket->data));
                break;
            case EnginePacket::PONG:
                if ($this->eio === 4) {
                    $this->clearPingTimeoutTimer();
                }
                break;
            case EnginePacket::CLOSE:
                $this->close();
                break;
            case EnginePacket::NOOP:
            case EnginePacket::UPGRADE:
                break;
            default:
                $this->protocolError('Unexpected engine.io packet type.');
                break;
        }
    }

    /**
     * 处理连接关闭.
     */
    public function onClose(): void
    {
        if ($this->cleaned) {
            return;
        }
        $this->cleaned = true;
        $this->closed = true;
        $this->clearTimers();

        $firstError = null;
        foreach (array_keys($this->namespaces) as $nsp) {
            try {
                $this->disconnectNamespace((string) $nsp);
            } catch (Throwable $e) {
                $this->namespaces = array_diff_key($this->namespaces, [$nsp => true]);
                $firstError ??= $e;
            }
        }

        if ($firstError !== null) {
            throw $firstError;
        }
    }

    /**
     * 关闭底层连接.
     */
    public function close(): bool
    {
        if ($this->closed) {
            return true;
        }
        $this->closed = true;
        $this->clearTimers();
        $connection = $this->connectionManager->get($this->id);
        if ($connection === null) {
            return true;
        }
        return $connection->close();
    }

    /**
     * 触发事件.
     */
    public function dispatchEvent(string $event, string $nsp, FrameInterface $frame, ?array $args = null): mixed
    {
        $nsp = $this->normalizeNamespace($nsp);
        if ($args === null) {
            $data = $frame->getData();
            if ($data === null) {
                $args = [];
            } elseif (is_array($data) && array_is_list($data)) {
                $args = $data;
            } else {
                $args = [$data];
            }
        }

        return $this->dispatch($frame, function () use ($event, $nsp, $args) {
            $params = $args;
            array_unshift($params, $this->makeSocket($this->id, $nsp));
            return $this->event->trigger($event, $nsp, ...$params);
        });
    }

    /**
     * 处理消息.
     */
    protected function handleMessage(FrameInterface $frame, EnginePacket $enginePacket): void
    {
        try {
            $packet = Packet::fromString($enginePacket->data);
        } catch (ProtocolException $e) {
            $this->protocolError($e->getMessage());
            return;
        }

        switch ($packet->type) {
            case Packet::OPEN:
                $this->handleConnect($packet->nsp);
                break;
            case Packet::EVENT:
                $this->handleEvent($frame, $packet);
                break;
            case Packet::CLOSE:
                $this->disconnectNamespace($packet->nsp);
                break;
            case Packet::ACK:
            case Packet::CONNECT_ERROR:
                break;
            default:
                $this->protocolError('Unsupported socket.io packet type.', $packet->nsp);
                break;
        }
    }

    /**
     * 处理命名空间连接.
     */
    protected function handleConnect(string $nsp): void
    {
        $nsp = $this->normalizeNamespace($nsp);
        if (! $this->isKnownNamespace($nsp)) {
            $this->sendConnectError($nsp, 'Invalid namespace');
            return;
        }
        $this->connectNamespace($nsp);
    }

    /**
     * 处理事件包.
     */
    protected function handleEvent(FrameInterface $frame, Packet $packet): void
    {
        $nsp = $this->normalizeNamespace($packet->nsp);
        if (! isset($this->namespaces[$nsp])) {
            return;
        }

        $data = is_array($packet->data) ? $packet->data : [];
        $event = array_shift($data);
        $params = array_values($data);
        $result = $this->dispatchEvent((string) $event, $nsp, Frame::from($frame, $params), $params);
        if ($packet->id !== null) {
            $respPacket = Packet::create(Packet::ACK, [
                'id' => $packet->id,
                'nsp' => $nsp,
                'data' => $this->normalizeAckData($result),
            ]);
            $this->push($respPacket);
        }
    }

    /**
     * 建立命名空间连接.
     */
    protected function connectNamespace(string $nsp, bool $sendAck = true): void
    {
        $nsp = $this->normalizeNamespace($nsp);
        if (! $this->isKnownNamespace($nsp)) {
            $this->sendConnectError($nsp, 'Invalid namespace');
            return;
        }

        if (isset($this->namespaces[$nsp])) {
            if ($sendAck) {
                $this->sendConnectAck($nsp);
            }
            return;
        }

        $this->namespaces[$nsp] = true;
        SocketIOCollector::join($nsp, $this->getSid());
        if ($sendAck) {
            $this->sendConnectAck($nsp);
        }
        $this->dispatchNamespaceEvent(EventInterface::ON_CONNECT, $nsp);
    }

    /**
     * 退出命名空间（只清理该命名空间）.
     */
    protected function disconnectNamespace(string $nsp): void
    {
        $nsp = $this->normalizeNamespace($nsp);
        if (! isset($this->namespaces[$nsp])) {
            return;
        }
        unset($this->namespaces[$nsp]);
        SocketIOCollector::leave($nsp, $this->getSid());
        $this->dispatchNamespaceEvent(EventInterface::ON_DISCONNECT, $nsp);
    }

    protected function sendConnectAck(string $nsp): void
    {
        $decoded = ['nsp' => $nsp];
        if ($this->eio !== 3) {
            $decoded['data'] = ['sid' => $this->getSid()];
        }
        $this->push(Packet::create(Packet::OPEN, $decoded));
    }

    protected function sendConnectError(string $nsp, string $message): void
    {
        $this->push(Packet::create(Packet::CONNECT_ERROR, [
            'nsp' => $nsp,
            'data' => ['message' => $message],
        ]));
    }

    /**
     * 协议错误统一处理：返回 CONNECT_ERROR 并关闭底层连接.
     */
    protected function protocolError(string $message, string $nsp = '/'): void
    {
        if ($this->closed) {
            return;
        }
        $this->sendConnectError($nsp, $message);
        $this->close();
    }

    protected function rejectEngineIo3(): void
    {
        $this->push(EnginePacket::close());
        $this->close();
    }

    /**
     * 启动服务端 PING 定时器（EIO4）.
     */
    protected function startPingInterval(): void
    {
        if (isset($this->pingIntervalTimer)) {
            return;
        }
        $this->pingIntervalTimer = $this->timer->tick($this->config['ping_interval'], function (): void {
            if ($this->closed || $this->cleaned) {
                return;
            }
            $this->push(EnginePacket::ping());
            $this->resetPingTimeout($this->config['ping_timeout']);
        });
    }

    /**
     * 重置超时PING.
     */
    protected function resetPingTimeout(int $timeout): void
    {
        $this->clearPingTimeoutTimer();
        $this->pingTimeoutTimer = $this->timer->after($timeout, function (): void {
            $this->pingTimeoutTimer = null;
            $this->close();
        });
    }

    protected function clearPingTimeoutTimer(): void
    {
        if (isset($this->pingTimeoutTimer)) {
            $this->timer->del($this->pingTimeoutTimer);
            $this->pingTimeoutTimer = null;
        }
    }

    protected function clearTimers(): void
    {
        $this->clearPingTimeoutTimer();
        if (isset($this->pingIntervalTimer)) {
            $this->timer->del($this->pingIntervalTimer);
            $this->pingIntervalTimer = null;
        }
    }

    protected function normalizeAckData(mixed $result): array
    {
        if ($result === null) {
            return [];
        }
        if (is_array($result) && array_is_list($result)) {
            return $result;
        }
        return [$result];
    }

    /*
     * 创建socket
     */
    protected function makeSocket(int $id, string $nsp = '/'): Socket
    {
        $params = [
            $this->connectionManager,
            $this->container,
            SocketIOCollector::getRoom($nsp),
            $this->sidProvider,
            $id,
            $nsp,
        ];
        return $this->container->make(Socket::class, $params, true);
    }

    /**
     * 触发命名空间生命周期事件.
     */
    protected function dispatchNamespaceEvent(string $event, string $nsp): void
    {
        $this->dispatchEvent($event, $nsp, Frame::make($this->id, opcode: match ($event) {
            EventInterface::ON_CONNECT => Opcode::CONTINUATION,
            EventInterface::ON_DISCONNECT => Opcode::CLOSE,
            default => Opcode::TEXT,
        }));
    }

    protected function normalizeNamespace(string $nsp): string
    {
        if ($nsp === '') {
            return '/';
        }
        if ($nsp[0] !== '/') {
            return '/' . $nsp;
        }
        return $nsp;
    }

    protected function isKnownNamespace(string $nsp): bool
    {
        if ($nsp === '/') {
            return true;
        }
        return in_array($nsp, $this->event->namespaces(), true);
    }
}
