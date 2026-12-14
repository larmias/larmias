<?php

declare(strict_types=1);

namespace Larmias\Engine\WorkerMan\WebSocket;

use Larmias\Engine\Constants\Event;
use Larmias\Engine\WorkerMan\Server as BaseServer;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use stdClass;
use Throwable;

class Server extends BaseServer
{
    /**
     * @var string
     */
    protected string $protocol = 'websocket';

    /**
     * 同时绑定到连接上，兼容只读取连接级回调的旧版 Websocket/Ws 协议
     * @param TcpConnection $tcpConnection
     * @return void
     */
    public function onConnect(TcpConnection $tcpConnection): void
    {
        $tcpConnection->onWebSocketConnect = [$this, 'onWebSocketConnect'];
        $tcpConnection->onWebSocketClose = [$this, 'onWebSocketClose'];
    }

    /**
     * @param TcpConnection $tcpConnection
     * @param Request $request
     * @return void
     */
    public function onWebSocketConnect(TcpConnection $tcpConnection, Request $request): void
    {
        try {
            $tcpConnection->request = $request;
            if ($tcpConnection->context === null) {
                $tcpConnection->context = new stdClass();
            }
            $tcpConnection->context->larmiasWsOpen = true;
            $connection = new Connection($tcpConnection);
            $this->trigger(Event::ON_OPEN, [$connection]);
        } catch (Throwable $e) {
            $this->logException($e);
            $tcpConnection->close();
        } finally {
            $this->clearContext();
        }
    }

    /**
     * @param TcpConnection $tcpConnection
     * @param mixed $data
     * @return void
     */
    public function onMessage(TcpConnection $tcpConnection, mixed $data): void
    {
        try {
            $connection = new Connection($tcpConnection);
            $frame = Frame::from($connection->getFd(), $data);
            $this->trigger(Event::ON_MESSAGE, [$connection, $frame]);
        } catch (Throwable $e) {
            $this->logException($e);
        } finally {
            $this->clearContext();
        }
    }

    /**
     * 客户端发送关闭帧：触发关闭事件后必须主动关闭连接
     * @param TcpConnection $tcpConnection
     * @return void
     */
    public function onWebSocketClose(TcpConnection $tcpConnection): void
    {
        // 回送 close 帧（状态码 1000），保证对端完成正常的关闭握手
        $tcpConnection->send("\x88\x02\x03\xe8", true);
        try {
            $this->triggerWsClose($tcpConnection);
        } catch (Throwable $e) {
            $this->logException($e);
        } finally {
            $tcpConnection->close();
            $this->clearContext();
        }
    }

    /**
     * TCP 连接关闭（含异常断开）：补发关闭事件
     * @param TcpConnection $tcpConnection
     * @return void
     */
    public function onClose(TcpConnection $tcpConnection): void
    {
        try {
            $this->triggerWsClose($tcpConnection);
        } catch (Throwable $e) {
            $this->logException($e);
        } finally {
            $this->clearContext();
        }
    }

    /**
     * @param TcpConnection $tcpConnection
     * @return void
     */
    protected function triggerWsClose(TcpConnection $tcpConnection): void
    {
        $context = $tcpConnection->context;
        if ($context === null || empty($context->larmiasWsOpen) || !empty($context->larmiasWsClosed)) {
            return;
        }

        $context->larmiasWsClosed = true;
        $this->trigger(Event::ON_CLOSE, [new Connection($tcpConnection)]);
    }
}
