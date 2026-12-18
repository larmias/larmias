<?php

declare(strict_types=1);

namespace Larmias\Client;

use InvalidArgumentException;
use Larmias\Client\Traits\AssertsHttpTokens;
use Larmias\Client\WebSocket\Frame;
use Larmias\Client\WebSocket\Protocol;
use Larmias\Contracts\Client\SocketInterface;
use Larmias\Contracts\Protocol\ProtocolException;
use Larmias\Support\Traits\HasEvents;
use RuntimeException;
use Throwable;

use function array_key_exists;
use function array_merge;
use function array_shift;
use function base64_encode;
use function count;
use function explode;
use function hash_equals;
use function in_array;
use function is_array;
use function is_callable;
use function is_string;
use function mb_check_encoding;
use function mb_strcut;
use function microtime;
use function parse_url;
use function preg_match;
use function preg_split;
use function random_bytes;
use function sha1;
use function str_contains;
use function strcasecmp;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function trim;
use function usleep;

class WebSocketClient
{
    use HasEvents;
    use AssertsHttpTokens;

    /** 握手响应头的大小上限，防止恶意服务端无限追加头部 */
    private const MAX_HANDSHAKE_SIZE = 65536;

    /** @var array<string, mixed> */
    protected array $options = [
        'host' => '127.0.0.1',
        'port' => 80,
        'timeout' => 3,
        'ping_interval' => 0,
        'ping_data' => '',
        'auto_connect' => false,
        'break_reconnect' => false,
        // null = 自动：握手时若存在事件循环且处于协程中则启用异步，否则保持同步阻塞
        'async' => null,
        'protocol' => Protocol::class,
        'wait_sleep' => 0.01,
        'headers' => [],
        'path' => '/',
        'query' => '',
        'ssl' => false,
        'ssl_options' => [],
        'event' => [],
        'max_package_size' => 8 * 1024 * 1024,
        'max_message_size' => 8 * 1024 * 1024,
    ];

    protected ?TcpClient $client = null;

    protected ?string $secWebSocketKey = null;

    protected bool $isHandshake = false;

    protected bool $closing = false;

    protected bool $reconnecting = false;

    protected bool $suppressCloseEvent = false;

    protected ?int $heartbeatTimerId = null;

    /**
     * 最近一次收到任意帧的时间；收到帧即说明对端存活.
     */
    protected float $lastFrameAt = 0.0;

    /**
     * 最近一次发出 PING 的时间；它之后没有收到任何帧就判定对端失联.
     */
    protected float $lastPingAt = 0.0;

    /**
     * 当前连接是否因协议错误而关闭，协议错误不能触发自动重连.
     */
    private bool $protocolError = false;

    /**
     * 未完成分片消息的状态：操作码、已累计内容与累计字节数.
     */
    private ?int $messageOpcode = null;

    private string $messagePayload = '';

    private int $messageSize = 0;

    /**
     * @param array<string, mixed> $options
     */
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

    public function __destruct()
    {
        if ($this->client === null) {
            return;
        }

        try {
            $this->shutdown(true, 1000, '', false);
        } catch (Throwable) {
            // 析构中抛异常是致命错误
        }
    }

    /**
     * 建立 TCP 连接并完成 WebSocket 握手.
     */
    public function connect(): bool
    {
        if ($this->isConnected()) {
            return true;
        }

        $this->protocolError = false;
        $this->resetMessageState();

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
                'ssl' => (bool) $this->options['ssl'],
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

            if (! $this->client->connect()) {
                throw new RuntimeException('Failed to connect WebSocket server');
            }

            if (! $this->handshake()) {
                throw new RuntimeException('WebSocket handshake failed');
            }

            return $this->isConnected();
        } catch (Throwable $e) {
            $this->isHandshake = false;
            $this->stopHeartbeat();
            $this->resetMessageState();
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
     * 发送数据帧.
     */
    public function send(Frame|string $data, int $opcode = Frame::OPCODE_TEXT): false|int
    {
        if (! $this->isConnected() || $this->client === null) {
            return false;
        }

        $frame = $data instanceof Frame ? $data : Frame::create($data, $opcode);
        // 客户端帧必须掩码，且这里直接发送编码后的帧，避免 TcpClient 协议层二次编码
        $frame->setMasked(true);
        return $this->client->send($frame->encode(), ['rawData' => true]);
    }

    /**
     * 接收一个 WebSocket 帧.
     * @param array<string, mixed> $options
     */
    public function recv(array $options = []): ?Frame
    {
        if (! $this->isHandshake || $this->client === null) {
            return null;
        }

        $client = $this->client;
        $success = $options['success'] ?? null;
        if ($success !== null && ! is_callable($success)) {
            throw new InvalidArgumentException('The "success" option of recv() must be callable');
        }

        if ($client->isAsync() && $success !== null) {
            unset($options['success']);
            $options['success'] = function (mixed $result) use ($client, $success): void {
                if ($this->client !== $client) {
                    return;
                }
                if ($result === false || $result === '') {
                    $success($result === '' ? false : $result);
                    return;
                }
                $frame = $this->resolveFrame($client, $result);
                if ($frame === null) {
                    return;
                }
                $this->dispatchFrame($frame);
                $success($frame);
            };

            try {
                $client->recv($options);
            } catch (ProtocolException $e) {
                if ($this->client === $client) {
                    $this->failProtocol($e);
                }
            }
            return null;
        }

        if ($success !== null) {
            unset($options['success']);
        }

        try {
            $result = $client->recv($options);
        } catch (ProtocolException $e) {
            // 同步模式下帧由 TcpClient 内部协议处理器解码，解析失败会从这里抛出；
            // 字节流已失步，只能按协议错误处理并断开，异常不能交给调用方
            if ($this->client === $client) {
                $this->failProtocol($e);
            }
            return null;
        }

        if ($result === false || $result === null) {
            if ($success !== null && $result === false) {
                $success($result);
            }
            return null;
        }

        $frame = $this->resolveFrame($client, $result);
        if ($frame === null) {
            return null;
        }

        // 先派发数据再处理控制帧，保证业务先拿到帧、再收到 CLOSE
        $this->dispatchFrame($frame);
        if ($success !== null) {
            $success($frame);
        }
        return $frame;
    }

    /**
     * 接收一条完整消息，自动重组分片；控制帧已由 handleFrame 处理并跳过.
     * @param array<string, mixed> $options
     */
    public function recvMessage(array $options = []): ?Frame
    {
        $timeout = array_key_exists('timeout', $options)
            ? (float) $options['timeout']
            : (float) $this->options['timeout'];
        $deadline = $timeout > 0 ? microtime(true) + $timeout : 0.0;

        while (true) {
            $recvOptions = $options;
            if ($deadline > 0) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0) {
                    return null;
                }
                $recvOptions['timeout'] = $remaining;
            }

            $frame = $this->recv($recvOptions);
            if ($frame === null) {
                // 读取超时时保留未完成的分片状态，下次调用继续组装
                if (! $this->isHandshake || $this->client === null) {
                    $this->resetMessageState();
                }
                return null;
            }

            if ($frame->isControl()) {
                continue;
            }

            if ($frame->getOpcode() === Frame::OPCODE_CONTINUATION) {
                if ($this->messageOpcode === null) {
                    $this->failProtocol(new ProtocolException('Invalid WebSocket frame: unexpected continuation'));
                    return null;
                }
                $payload = $frame->getPayload();
                $this->messageSize += strlen($payload);
                if ($this->exceedsMaxMessageSize($this->messageSize)) {
                    $this->failProtocol(new ProtocolException('WebSocket message exceeds maximum size'));
                    return null;
                }
                $this->messagePayload .= $payload;
            } else {
                if ($this->messageOpcode !== null) {
                    // 上一条分片消息尚未收完就出现新的数据帧，字节流已失步
                    $this->failProtocol(new ProtocolException(
                        'Invalid WebSocket frame: unexpected data frame before continuation'
                    ));
                    return null;
                }
                $this->messageOpcode = $frame->getOpcode();
                $this->messagePayload = $frame->getPayload();
                $this->messageSize = strlen($this->messagePayload);
                if ($this->exceedsMaxMessageSize($this->messageSize)) {
                    $this->failProtocol(new ProtocolException('WebSocket message exceeds maximum size'));
                    return null;
                }
            }

            if ($frame->isFin()) {
                $opcode = $this->messageOpcode;
                $payload = $this->messagePayload;
                $this->resetMessageState();
                if ($opcode === Frame::OPCODE_TEXT && ! mb_check_encoding($payload, 'UTF-8')) {
                    $this->failProtocol(new ProtocolException('Invalid WebSocket frame: invalid UTF-8 text payload'));
                    return null;
                }
                return Frame::create($payload, $opcode, true, false);
            }
        }
    }

    public function sendText(string $data): false|int
    {
        return $this->send($data, Frame::OPCODE_TEXT);
    }

    public function sendBinary(string $data): false|int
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

    /**
     * 主动发送关闭帧并断开连接.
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
     * 完全释放连接资源.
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
     * 断开后重新连接并完成握手；只有成功才触发 reconnect 事件.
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

    /**
     * @param array<string, mixed> $options
     */
    public function setOptions(array $options = []): self
    {
        // 先解析 uri 再合并：同批显式传入的 host/port/path/ssl 应当覆盖 uri
        if (isset($options['uri'])) {
            $this->parseUri($options['uri']);
        }

        $this->options = array_merge($this->options, $options);

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * 是否完成 WebSocket 握手并可收发数据.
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

    /**
     * 发送握手请求并校验响应.
     */
    protected function handshake(): bool
    {
        $this->secWebSocketKey = base64_encode(random_bytes(16));

        $path = $this->options['path'];
        if (! empty($this->options['query'])) {
            $path .= (str_contains($path, '?') ? '&' : '?') . $this->options['query'];
        }

        $defaultPort = $this->options['ssl'] ? 443 : 80;
        $headers = [
            'Host' => $this->options['host'] . ((int) $this->options['port'] === $defaultPort ? '' : ':' . $this->options['port']),
            'Upgrade' => 'websocket',
            'Connection' => 'Upgrade',
            'Sec-WebSocket-Key' => $this->secWebSocketKey,
            'Sec-WebSocket-Version' => '13',
        ];

        foreach ($this->options['headers'] as $name => $value) {
            $headers[$name] = $value;
        }

        $this->client->send($this->buildHandshakeRequest($path, $headers), ['rawData' => true]);

        $response = $this->readHandshakeResponse($this->client->getSocket(), (float) $this->options['timeout']);

        if (! $this->validateHandshakeResponse($response)) {
            return false;
        }

        // 握手响应可能和首个 WebSocket 帧在同一个 TCP 包中，保留剩余字节
        $headerEnd = $this->findHeaderEnd($response);
        $remainder = $headerEnd === null ? '' : substr($response, $headerEnd);

        $this->isHandshake = true;
        $this->client->setOptions([
            'async' => $this->options['async'],
            'protocol' => $this->options['protocol'],
            'max_package_size' => $this->options['max_package_size'],
            'break_reconnect' => false,
            'recv_timeout' => $this->options['timeout'],
        ]);

        $client = $this->client;
        $pending = [];
        $this->registerClientEvents($pending);
        $this->startHeartbeat();
        if ($remainder !== '') {
            $client->pushData($remainder);
        }

        $this->fireEvent(Constants::EVENT_CONNECT, $this);
        // The connect callback may yield, close or replace this connection.
        for ($i = 0; $this->client === $client && isset($pending[$i]); ++$i) {
            $this->dispatchFrame($pending[$i]);
        }
        $pending = null;
        return true;
    }

    /**
     * 读取握手响应，直到头部结束或超时.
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
                if (! $socket->isConnected()) {
                    break;
                }
                usleep(1000);
                continue;
            }

            $response .= $data;
            if (strlen($response) >= self::MAX_HANDSHAKE_SIZE) {
                throw new RuntimeException('WebSocket handshake response too large');
            }
        }

        return $response;
    }

    /**
     * 返回 HTTP 头结束位置，兼容 CRLF 和 LF.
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

    /**
     * @param array<string, mixed> $headers
     */
    protected function buildHandshakeRequest(string $path, array $headers): string
    {
        $this->assertNoCrlf('path', $path);
        $request = "GET {$path} HTTP/1.1\r\n";
        foreach ($headers as $name => $value) {
            $this->assertToken('header name', (string) $name);
            $values = is_array($value) ? $value : [$value];
            foreach ($values as $item) {
                $this->assertNoCrlf('header value of ' . $name, (string) $item);
            }
            $request .= $name . ': ' . implode(', ', $values) . "\r\n";
        }
        return $request . "\r\n";
    }

    protected function validateHandshakeResponse(string $response): bool
    {
        $headerEnd = $this->findHeaderEnd($response);
        if ($headerEnd === null) {
            return false;
        }

        $lines = preg_split('/\r?\n/', substr($response, 0, $headerEnd));
        if ($lines === false) {
            return false;
        }

        $statusLine = array_shift($lines);
        if (! is_string($statusLine) || preg_match('/^HTTP\/\d\.\d\s+101(?:\s+.*)?$/', $statusLine) !== 1) {
            return false;
        }

        $headers = [];
        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }
            if (! str_contains($line, ':')) {
                return false;
            }
            [$name, $value] = explode(':', $line, 2);
            $name = strtolower(trim($name));
            if ($name === '') {
                return false;
            }
            $headers[$name][] = trim($value);
        }

        if (! $this->headerHasToken($headers, 'upgrade', 'websocket')) {
            return false;
        }
        if (! $this->headerHasToken($headers, 'connection', 'upgrade')) {
            return false;
        }

        $expectedAccept = base64_encode(sha1(
            $this->secWebSocketKey . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11',
            true
        ));

        $accept = $headers['sec-websocket-accept'] ?? [];
        return count($accept) === 1 && hash_equals($expectedAccept, $accept[0]);
    }

    /**
     * @param null|array<int, mixed> $pending
     */
    protected function registerClientEvents(?array &$pending = null): void
    {
        $client = $this->client;

        $client->on(Constants::EVENT_DATA, function (mixed $data) use (&$pending, $client): void {
            // 重连后旧连接残留的帧不能再派发到新连接上
            if ($this->client !== $client) {
                return;
            }
            if ($pending !== null) {
                $pending[] = $data;
                return;
            }
            $this->dispatchFrame($data);
        });

        $client->on(Constants::EVENT_CLOSE, function () use ($client): void {
            if ($this->client !== $client) {
                return;
            }
            // 连接已经没了，心跳必须停，否则 tick 定时器会一直空转并拖住事件循环
            $this->stopHeartbeat();
            $wasHandshake = $this->isHandshake;
            $this->isHandshake = false;
            if ($this->suppressCloseEvent) {
                return;
            }
            if ($wasHandshake) {
                $this->fireEvent(Constants::EVENT_CLOSE, $this);
                $this->tryReconnect();
            }
        });

        $client->on(Constants::EVENT_ERROR, function (Throwable $e) use ($client): void {
            if ($this->client !== $client) {
                return;
            }
            if ($client->hasProtocolError()) {
                $this->protocolError = true;
            }
            $this->fireEvent(Constants::EVENT_ERROR, $e);
        });
    }

    /**
     * 处理控制帧（ping 自动回 pong，close 完成关闭握手）.
     */
    protected function handleFrame(Frame $frame): void
    {
        // 收到任意帧都说明对端存活，心跳据此判定失联
        $this->lastFrameAt = microtime(true);

        if ($frame->isPing()) {
            $this->pong($frame->getPayload());
        } elseif ($frame->isClose()) {
            // 关闭帧不交给用户事件重复处理，统一由这里完成关闭握手
            $this->shutdown(false, $frame->getCloseCode() ?: 1000, $frame->getCloseReason(), true);
            $this->tryReconnect();
        }
    }

    /**
     * 协议解析失败：派发 error 事件后彻底关闭连接.
     *
     * 协议错误说明字节流已失步，重连后同样无法继续，因此这里刻意不调用 tryReconnect()，
     * break_reconnect 对协议错误不生效。
     */
    protected function failProtocol(Throwable $e): void
    {
        $this->protocolError = true;
        $this->fireEvent(Constants::EVENT_ERROR, $e);
        $this->shutdown(true, 1002, '', true);
    }

    /**
     * 断线后按 break_reconnect 重连；重连失败时 connect() 已清理连接，异常不能逃出事件循环.
     */
    protected function tryReconnect(): void
    {
        if ($this->protocolError || ! $this->options['break_reconnect'] || $this->closing || $this->reconnecting) {
            return;
        }

        try {
            $this->reconnect();
        } catch (Throwable) {
        }
    }

    protected function startHeartbeat(): void
    {
        $this->stopHeartbeat();

        $timer = Runtime::getTimer();
        if (! $this->options['ping_interval'] || $timer === null) {
            return;
        }

        // 同步模式下帧只能靠用户主动 recv() 消费，心跳发出的 PING 收不到回包也读不到，
        // 定时器会把健康连接误判为失联，因此只在异步（事件驱动）模式下启动
        if ($this->client === null || ! $this->client->isAsync()) {
            return;
        }

        $this->heartbeatTimerId = $timer->tick($this->options['ping_interval'], function (): void {
            $this->heartbeat();
        });
    }

    protected function stopHeartbeat(): void
    {
        $timer = Runtime::getTimer();
        if ($this->heartbeatTimerId !== null && $timer !== null) {
            $timer->del($this->heartbeatTimerId);
        }
        $this->heartbeatTimerId = null;
        $this->lastFrameAt = 0.0;
        $this->lastPingAt = 0.0;
    }

    /**
     * 发送 PING 控制帧；上一个 PING 发出后没有收到任何帧则判定对端失联.
     */
    protected function heartbeat(): void
    {
        if (! $this->isConnected()) {
            // 连接已断开，定时器没有继续存在的意义，否则会空转到进程退出
            $this->stopHeartbeat();
            return;
        }

        if ($this->lastPingAt > 0.0 && $this->lastFrameAt <= $this->lastPingAt) {
            $this->shutdown(false, 1000, '', true);
            $this->tryReconnect();
            return;
        }

        if ($this->ping($this->options['ping_data'])) {
            $this->lastPingAt = microtime(true);
        }
    }

    protected function sendControlFrame(Frame $frame): bool
    {
        if (! $this->isConnected() || $this->client === null) {
            return false;
        }
        $frame->setMasked(true);
        return $this->client->send($frame->encode(), ['rawData' => true]) !== false;
    }

    /**
     * 统一的关闭实现，保证 close 事件只触发一次
     */
    protected function shutdown(bool $destroyClient, int $code, string $reason, bool $fireClose): bool
    {
        $wasHandshake = $this->isHandshake;
        $client = $this->client;
        $this->resetMessageState();

        $this->stopHeartbeat();

        if ($wasHandshake && $client !== null && $client->isConnected()) {
            try {
                // 关闭帧必须走 TcpClient 的发送队列，直接写 socket 会插到尚未排空的数据前面
                $client->send($this->encodeCloseFrame($code, $reason), ['rawData' => true]);
            } catch (Throwable) {
                // 关闭帧构造或发送失败不能挡住后续的资源释放
            }
        }

        $this->isHandshake = false;
        if ($client !== null) {
            $this->suppressCloseEvent = true;
            try {
                $client->destroy($destroyClient);
            } finally {
                $this->suppressCloseEvent = false;
                $this->client = null;
            }
        }

        if ($fireClose && $wasHandshake) {
            $this->fireEvent(Constants::EVENT_CLOSE, $this);
        }

        return true;
    }

    /**
     * 编码关闭帧；reason 超出控制帧容量时按 UTF-8 边界截断，避免 close() 抛异常.
     */
    protected function encodeCloseFrame(int $code, string $reason): string
    {
        // 控制帧 payload 上限 125 字节，其中前 2 字节是关闭码
        if (strlen($reason) > 123) {
            $reason = mb_strcut($reason, 0, 123, 'UTF-8');
        }

        $closeFrame = Frame::close($code, $reason);
        $closeFrame->setMasked(true);
        return $closeFrame->encode();
    }

    protected function parseUri(string $uri): void
    {
        $parsed = parse_url($uri);
        if ($parsed === false || empty($parsed['host'])) {
            throw new RuntimeException('Invalid WebSocket URI: ' . $uri);
        }

        $scheme = strtolower($parsed['scheme'] ?? 'ws');
        if (! in_array($scheme, ['ws', 'wss'], true)) {
            throw new RuntimeException('Unsupported WebSocket URI scheme: ' . $scheme);
        }

        $this->options['ssl'] = $scheme === 'wss';
        $this->options['host'] = $parsed['host'];
        $this->options['port'] = $parsed['port'] ?? ($scheme === 'wss' ? 443 : 80);
        $this->options['path'] = $parsed['path'] ?? '/';
        $this->options['query'] = $parsed['query'] ?? '';
    }

    /**
     * 按逗号拆分 HTTP 头并按大小写不敏感 token 检查.
     * @param array<string, string[]> $headers
     */
    private function headerHasToken(array $headers, string $name, string $token): bool
    {
        foreach ($headers[$name] ?? [] as $value) {
            foreach (explode(',', $value) as $part) {
                if (strcasecmp(trim($part), $token) === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 注册底层 TcpClient 事件.
     */
    private function dispatchFrame(mixed $data): void
    {
        $this->fireEvent(Constants::EVENT_DATA, $data);
        if ($data instanceof Frame) {
            $this->handleFrame($data);
        }
    }

    /**
     * 把底层读取结果规范化成 Frame，并统一处理解码错误.
     */
    private function resolveFrame(TcpClient $client, mixed $result): ?Frame
    {
        if ($result instanceof Frame) {
            if ($result->isMasked()) {
                if ($this->client === $client) {
                    $this->failProtocol(new ProtocolException('Invalid WebSocket frame: server frames must not be masked'));
                }
                return null;
            }
            return $result;
        }

        try {
            return Frame::decode((string) $result, false);
        } catch (Throwable $e) {
            if ($this->client === $client) {
                $this->failProtocol($e instanceof ProtocolException ? $e : new ProtocolException($e->getMessage(), (int) $e->getCode(), $e));
            }
            return null;
        }
    }

    private function exceedsMaxMessageSize(int $size): bool
    {
        $max = (int) ($this->options['max_message_size'] ?? 0);
        return $max > 0 && $size > $max;
    }

    private function resetMessageState(): void
    {
        $this->messageOpcode = null;
        $this->messagePayload = '';
        $this->messageSize = 0;
    }
}
