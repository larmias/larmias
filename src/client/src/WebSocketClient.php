<?php

declare(strict_types=1);

namespace Larmias\Client;

use Larmias\Client\WebSocket\Frame;
use Larmias\Client\WebSocket\Protocol;
use Larmias\Contracts\Client\SocketInterface;
use Larmias\Support\Traits\HasEvents;
use RuntimeException;
use Throwable;
use function array_merge;
use function base64_encode;
use function in_array;
use function is_array;
use function microtime;
use function parse_url;
use function preg_match;
use function random_bytes;
use function sha1;
use function str_contains;
use function strpos;
use function strtolower;
use function substr;
use function trim;
use function usleep;

class WebSocketClient
{
    use HasEvents;

    protected array $options = [
        'host' => '127.0.0.1',
        'port' => 80,
        'timeout' => 3,
        'ping_interval' => 0,
        'ping_data' => '',
        'auto_connect' => false,
        'break_reconnect' => false,
        'async' => false,
        'protocol' => Protocol::class,
        'wait_sleep' => 0.01,
        'headers' => [],
        'path' => '/',
        'query' => '',
        'ssl' => false,
        'ssl_options' => [],
        'event' => [],
    ];

    protected ?TcpClient $client = null;

    protected ?string $secWebSocketKey = null;

    protected bool $isHandshake = false;

    protected bool $closing = false;

    protected bool $reconnecting = false;

    protected bool $suppressCloseEvent = false;

    public function __construct(array $options = [])
    {
        $this->setOptions($options);
        foreach ($this->options['event'] as $event => $callback) {
            $this->on($event, $callback);
        }
        if ($this->options['auto_connect']) {
            $this->connect();
        }
    }

    /**
     * 建立 TCP 连接并完成 WebSocket 握手
     */
    public function connect(): bool
    {
        if ($this->isConnected()) {
            return true;
        }

        if ($this->client !== null && $this->client->isConnected()) {
            $this->client->destroy();
        }

        try {
            $this->client = new TcpClient([
                'host' => $this->options['host'],
                'port' => $this->options['port'],
                'timeout' => $this->options['timeout'],
                'send_timeout' => $this->options['timeout'],
                'recv_timeout' => $this->options['timeout'],
                'async' => false,
                'protocol' => null,
                'ssl' => (bool)$this->options['ssl'],
                'rw_timeout' => $this->options['timeout'],
                'ping_interval' => 0,
                'break_reconnect' => false,
                'auto_connect' => false,
            ]);

            if ($this->options['ssl']) {
                $ssl = is_array($this->options['ssl_options']) ? $this->options['ssl_options'] : [];
                $this->client->getSocket()->setOptions([
                    'context' => [
                        'ssl' => array_merge([
                            'verify_peer' => true,
                            'verify_peer_name' => true,
                        ], $ssl),
                    ],
                ]);
            }

            if (!$this->client->connect()) {
                throw new RuntimeException('Failed to connect WebSocket server');
            }

            if (!$this->handshake()) {
                throw new RuntimeException('WebSocket handshake failed');
            }

            return $this->isConnected();
        } catch (Throwable $e) {
            $this->isHandshake = false;
            if ($this->client !== null) {
                $this->suppressCloseEvent = true;
                $this->client->destroy();
                $this->suppressCloseEvent = false;
                $this->client = null;
            }
            throw new RuntimeException('WebSocket connect failed: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * 发送握手请求并校验响应
     */
    protected function handshake(): bool
    {
        $this->secWebSocketKey = base64_encode(random_bytes(16));

        $path = $this->options['path'];
        if (!empty($this->options['query'])) {
            $path .= (str_contains($path, '?') ? '&' : '?') . $this->options['query'];
        }

        $defaultPort = $this->options['ssl'] ? 443 : 80;
        $headers = [
            'Host' => $this->options['host'] . ((int)$this->options['port'] === $defaultPort ? '' : ':' . $this->options['port']),
            'Upgrade' => 'websocket',
            'Connection' => 'Upgrade',
            'Sec-WebSocket-Key' => $this->secWebSocketKey,
            'Sec-WebSocket-Version' => '13',
        ];

        foreach ($this->options['headers'] as $name => $value) {
            $headers[$name] = $value;
        }

        $this->client->send($this->buildHandshakeRequest($path, $headers), ['rawData' => true]);

        $response = $this->readHandshakeResponse($this->client->getSocket(), (float)$this->options['timeout']);

        if (!$this->validateHandshakeResponse($response)) {
            return false;
        }

        // 握手响应可能和首个 WebSocket 帧在同一个 TCP 包中，保留剩余字节
        $headerEnd = $this->findHeaderEnd($response);
        $remainder = $headerEnd === null ? '' : substr($response, $headerEnd);

        $this->isHandshake = true;
        $this->client->setOptions([
            'async' => $this->options['async'],
            'protocol' => $this->options['protocol'],
            'ping_interval' => $this->options['ping_interval'],
            'ping_data' => $this->options['ping_data'],
            'break_reconnect' => false,
            'recv_timeout' => $this->options['timeout'],
        ]);

        $client = $this->client;
        $pending = [];
        $this->registerClientEvents($pending);
        if ($remainder !== '') {
            $client->pushData($remainder);
        }

        $this->fireEvent(Constants::EVENT_CONNECT, $this);
        // The connect callback may yield, close or replace this connection.
        for ($i = 0; $this->client === $client && isset($pending[$i]); $i++) {
            $this->dispatchFrame($pending[$i]);
        }
        $pending = null;
        return true;
    }

    /**
     * 读取握手响应，直到头部结束或超时
     * @param SocketInterface $socket
     * @param float $timeout
     * @return string
     */
    protected function readHandshakeResponse(SocketInterface $socket, float $timeout): string
    {
        $response = '';
        $deadline = $timeout > 0 ? microtime(true) + $timeout : 0.0;

        while ($this->findHeaderEnd($response) === null) {
            if ($deadline > 0 && microtime(true) >= $deadline) {
                break;
            }

            $data = $socket->recv(8192);
            if ($data === false) {
                break;
            }
            if ($data === '') {
                if (!$socket->isConnected()) {
                    break;
                }
                usleep(1000);
                continue;
            }

            $response .= $data;
        }

        return $response;
    }

    /**
     * 返回 HTTP 头结束位置，兼容 CRLF 和 LF
     */
    protected function findHeaderEnd(string $response): ?int
    {
        $pos = strpos($response, "\r\n\r\n");
        if ($pos !== false) {
            return $pos + 4;
        }
        $pos = strpos($response, "\n\n");
        return $pos === false ? null : $pos + 2;
    }

    protected function buildHandshakeRequest(string $path, array $headers): string
    {
        $request = "GET {$path} HTTP/1.1\r\n";
        foreach ($headers as $name => $value) {
            $request .= "{$name}: {$value}\r\n";
        }
        return $request . "\r\n";
    }

    protected function validateHandshakeResponse(string $response): bool
    {
        if (!preg_match('#HTTP/\d\.\d\s+(\d+)#', $response, $matches) || (int)$matches[1] !== 101) {
            return false;
        }

        $expectedAccept = base64_encode(sha1(
            $this->secWebSocketKey . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11',
            true
        ));

        if (!preg_match('/^Sec-WebSocket-Accept:\s*(\S+)/mi', $response, $matches)) {
            return false;
        }

        return trim($matches[1]) === $expectedAccept;
    }

    /**
     * 注册底层 TcpClient 事件
     */
    private function dispatchFrame(mixed $data): void
    {
        $this->fireEvent(Constants::EVENT_DATA, $data);
        if ($data instanceof Frame) {
            $this->handleFrame($data);
        }
    }

    protected function registerClientEvents(?array &$pending = null): void
    {
        $this->client->on(Constants::EVENT_DATA, function (mixed $data) use (&$pending): void {
            if ($pending !== null) {
                $pending[] = $data;
                return;
            }
            $this->dispatchFrame($data);
        });

        $this->client->on(Constants::EVENT_CLOSE, function (): void {
            $wasHandshake = $this->isHandshake;
            $this->isHandshake = false;
            if ($this->suppressCloseEvent) {
                return;
            }
            if ($wasHandshake) {
                $this->fireEvent(Constants::EVENT_CLOSE, $this);
            }
            if ($wasHandshake && $this->options['break_reconnect'] && !$this->closing && !$this->reconnecting) {
                try {
                    $this->reconnect();
                } catch (Throwable) {
                    // 重连失败时 connect() 已清理连接，异常不能逃出事件循环
                }
            }
        });
    }

    /**
     * 发送数据帧
     */
    public function send(string|Frame $data, int $opcode = Frame::OPCODE_TEXT): int|false
    {
        if (!$this->isConnected() || $this->client === null) {
            return false;
        }

        $frame = $data instanceof Frame ? $data : Frame::create($data, $opcode);
        // 客户端帧必须掩码，且这里直接发送编码后的帧，避免 TcpClient 协议层二次编码
        $frame->setMasked(true);
        return $this->client->send($frame->encode(), ['rawData' => true]);
    }

    /**
     * 接收一个 WebSocket 帧
     */
    public function recv(array $options = []): ?Frame
    {
        if (!$this->isHandshake || $this->client === null) {
            return null;
        }

        $result = $this->client->recv($options);
        if ($result === false || $result === null) {
            return null;
        }

        if ($result instanceof Frame) {
            $frame = $result;
        } else {
            try {
                $frame = Frame::decode((string)$result);
            } catch (Throwable) {
                return null;
            }
        }

        // 先派发数据再处理控制帧，保证业务先拿到帧、再收到 CLOSE
        if (!$this->options['async']) {
            // 同步模式下由 recv 派发数据事件，异步模式已在客户端事件里派发
            $this->fireEvent(Constants::EVENT_DATA, $frame);
        }
        $this->handleFrame($frame);
        return $frame;
    }

    /**
     * 处理控制帧（ping 自动回 pong，close 完成关闭握手）
     */
    protected function handleFrame(Frame $frame): void
    {
        if ($frame->isPing()) {
            $this->pong($frame->getPayload());
        } elseif ($frame->isClose()) {
            // 关闭帧不交给用户事件重复处理，统一由这里完成关闭握手
            $this->shutdown(false, $frame->getCloseCode() ?: 1000, $frame->getCloseReason(), true);
        }
    }

    public function sendText(string $data): int|false
    {
        return $this->send($data, Frame::OPCODE_TEXT);
    }

    public function sendBinary(string $data): int|false
    {
        return $this->send($data, Frame::OPCODE_BINARY);
    }

    public function ping(string $data = ''): bool
    {
        return $this->sendControlFrame(Frame::ping($data));
    }

    public function pong(string $data = ''): bool
    {
        return $this->sendControlFrame(Frame::pong($data));
    }

    protected function sendControlFrame(Frame $frame): bool
    {
        if (!$this->isConnected() || $this->client === null) {
            return false;
        }
        $frame->setMasked(true);
        return $this->client->send($frame->encode(), ['rawData' => true]) !== false;
    }

    /**
     * 主动发送关闭帧并断开连接
     */
    public function close(int $code = 1000, string $reason = ''): bool
    {
        $this->closing = true;
        try {
            return $this->shutdown(false, $code, $reason, true);
        } finally {
            $this->closing = false;
        }
    }

    /**
     * 完全释放连接资源
     */
    public function destroy(bool $destroy = true, int $code = 1000, string $reason = ''): bool
    {
        $this->closing = true;
        try {
            return $this->shutdown($destroy, $code, $reason, true);
        } finally {
            $this->closing = false;
        }
    }

    /**
     * 统一的关闭实现，保证 close 事件只触发一次
     */
    protected function shutdown(bool $destroyClient, int $code, string $reason, bool $fireClose): bool
    {
        $wasHandshake = $this->isHandshake;
        $client = $this->client;

        if ($wasHandshake && $client !== null && $client->isConnected()) {
            $closeFrame = Frame::close($code, $reason);
            $closeFrame->setMasked(true);
            $payload = $closeFrame->encode();

            if ($this->options['async']) {
                // 异步模式下 send() 只是入队，紧接着的 destroy() 会清空队列，
                // 关闭帧必须直接写出，否则对端永远收不到正常关闭
                $client->getSocket()->send($payload);
            } else {
                $client->send($payload, ['rawData' => true]);
            }
        }

        $this->isHandshake = false;
        if ($client !== null) {
            $this->suppressCloseEvent = true;
            $client->destroy($destroyClient);
            $this->suppressCloseEvent = false;
            $this->client = null;
        }

        if ($fireClose && $wasHandshake) {
            $this->fireEvent(Constants::EVENT_CLOSE, $this);
        }

        return true;
    }

    /**
     * 断开后重新连接并完成握手；只有成功才触发 reconnect 事件
     */
    public function reconnect(): bool
    {
        $this->reconnecting = true;
        try {
            $this->shutdown(true, 1000, '', false);
            $result = $this->connect();
            if ($result) {
                $this->fireEvent(Constants::EVENT_RECONNECT, $this);
            }
            return $result;
        } finally {
            $this->reconnecting = false;
        }
    }

    public function setOptions(array $options = []): self
    {
        $this->options = array_merge($this->options, $options);

        if (isset($options['uri'])) {
            $this->parseUri($options['uri']);
        }

        return $this;
    }

    protected function parseUri(string $uri): void
    {
        $parsed = parse_url($uri);
        if ($parsed === false || empty($parsed['host'])) {
            throw new RuntimeException('Invalid WebSocket URI: ' . $uri);
        }

        $scheme = strtolower($parsed['scheme'] ?? 'ws');
        if (!in_array($scheme, ['ws', 'wss'], true)) {
            throw new RuntimeException('Unsupported WebSocket URI scheme: ' . $scheme);
        }

        $this->options['ssl'] = $scheme === 'wss';
        $this->options['host'] = $parsed['host'];
        $this->options['port'] = $parsed['port'] ?? ($scheme === 'wss' ? 443 : 80);
        $this->options['path'] = $parsed['path'] ?? '/';
        $this->options['query'] = $parsed['query'] ?? '';
    }

    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * 是否完成 WebSocket 握手并可收发数据
     */
    public function isConnected(): bool
    {
        return $this->isHandshake && $this->client !== null && $this->client->isConnected();
    }

    public function isHandshake(): bool
    {
        return $this->isHandshake;
    }

    public function getClient(): ?TcpClient
    {
        return $this->client;
    }

    public function __destruct()
    {
        if ($this->client !== null) {
            $this->shutdown(true, 1000, '', false);
        }
    }
}
