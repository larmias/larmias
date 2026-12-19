<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Transport;

use Larmias\Ai\Bot\Contracts\TransportInterface;
use Larmias\Ai\Bot\Exceptions\BotException;
use Larmias\Client\Constants;
use Larmias\Client\Runtime;
use Larmias\Client\WebSocket\Frame;
use Larmias\Client\WebSocketClient;
use SplQueue;
use Throwable;

use function array_merge;
use function microtime;
use function min;
use function usleep;

/**
 * 基于框架 WebSocket 客户端的传输实现。
 *
 * - 无事件循环时走同步阻塞读取；
 * - 存在事件循环时开启 async 模式，收到的数据帧进入内部缓冲，由 receive() 拉取。
 *
 * 心跳与重连由 BotClient 负责，这里只处理帧收发与控制帧（ping/pong/close）。
 */
class WebSocketTransport implements TransportInterface
{
    private WebSocketClient $client;

    /**
     * @var null|SplQueue<string>
     */
    private ?SplQueue $buffer = null;

    /** 尚未收完的分片消息。 */
    private string $fragments = '';

    /** 分片消息的首帧 opcode，用于判断重组完成后是否为文本消息。 */
    private ?int $fragmentOpcode = null;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(string $url, array $options = [])
    {
        $options = array_merge([
            'uri' => $url,
            'timeout' => 10.0,
            'wait_sleep' => 0.01,
        ], $options);

        // 有事件循环时使用推送模式，数据帧先进缓冲；否则退回同步阻塞读
        $options['async'] = (bool) ($options['async'] ?? Runtime::getEventLoop() !== null);

        $this->client = new WebSocketClient($options);

        if ($options['async']) {
            $this->buffer = new SplQueue();
            $this->client->on(Constants::EVENT_DATA, function (mixed $data): void {
                if (! $data instanceof Frame || $this->buffer === null) {
                    return;
                }

                $payload = $this->reassemble($data);

                if ($payload !== null) {
                    $this->buffer->enqueue($payload);
                }
            });
        }
    }

    public function connect(): bool
    {
        $this->resetFragments();

        if ($this->buffer !== null) {
            while (! $this->buffer->isEmpty()) {
                $this->buffer->dequeue();
            }
        }

        try {
            return $this->client->connect();
        } catch (Throwable $e) {
            throw new BotException('WebSocket 连接失败: ' . $e->getMessage(), 0, $e);
        }
    }

    public function isConnected(): bool
    {
        return $this->client->isConnected();
    }

    public function isAsync(): bool
    {
        return $this->buffer !== null;
    }

    public function send(string $payload): bool
    {
        return $this->client->sendText($payload) !== false;
    }

    public function receive(?float $timeout = null): ?string
    {
        $timeout ??= 1.0;

        // 同步读的 timeout 为 0 会无限阻塞，这里收敛为 1ms 以便短轮询
        if ($timeout <= 0) {
            $timeout = 0.001;
        }

        if ($this->buffer !== null) {
            if ($this->buffer->isEmpty()) {
                $this->waitForData($timeout);
            }

            return $this->buffer->isEmpty() ? null : (string) $this->buffer->dequeue();
        }

        $deadline = microtime(true) + $timeout;

        while (true) {
            $remaining = $deadline - microtime(true);

            if ($remaining <= 0) {
                return null;
            }

            $frame = $this->client->recv(['timeout' => $remaining, 'length' => 65535]);

            if (! $frame instanceof Frame) {
                return null;
            }

            $payload = $this->reassemble($frame);

            if ($payload !== null) {
                return $payload;
            }
        }
    }

    public function close(): void
    {
        try {
            $this->client->close();
        } catch (Throwable) {
            // 关闭阶段的异常不应覆盖调用方流程
        }

        $this->resetFragments();

        if ($this->buffer !== null) {
            while (! $this->buffer->isEmpty()) {
                $this->buffer->dequeue();
            }
        }
    }

    /**
     * 重组分片消息，只有收完整的文本消息才返回内容。
     */
    private function reassemble(Frame $frame): ?string
    {
        // 控制帧由 WebSocketClient 处理，不参与消息重组
        if ($frame->isControl()) {
            return null;
        }

        if ($frame->getOpcode() === Frame::OPCODE_CONTINUATION) {
            if ($this->fragmentOpcode === null) {
                // 没有首帧的 continuation 说明字节流已失步，只能丢弃
                return null;
            }

            $this->fragments .= $frame->getPayload();
        } else {
            // 上一条分片消息没收完就出现新的数据帧，丢弃残留后按新消息处理
            $this->fragmentOpcode = $frame->getOpcode();
            $this->fragments = $frame->getPayload();
        }

        if (! $frame->isFin()) {
            return null;
        }

        $opcode = $this->fragmentOpcode;
        $payload = $this->fragments;
        $this->resetFragments();

        return $opcode === Frame::OPCODE_TEXT ? $payload : null;
    }

    private function resetFragments(): void
    {
        $this->fragments = '';
        $this->fragmentOpcode = null;
    }

    /**
     * 在协程运行时让出执行权等待数据，避免占用 CPU。
     */
    private function waitForData(float $timeout): void
    {
        // 没有协程就无法让出执行权，继续等待只会阻塞事件循环，数据永远推不进缓冲
        if (! Runtime::isCo()) {
            return;
        }

        $deadline = microtime(true) + $timeout;

        while ($this->buffer !== null && $this->buffer->isEmpty() && $this->client->isConnected()) {
            $remaining = $deadline - microtime(true);

            if ($remaining <= 0) {
                return;
            }

            // 剩余时间可能不足 1ms 最低不小于 0.001 的时长
            $sleep = max(0.001, min(0.02, $remaining));
            $timer = Runtime::getTimer();

            if ($timer !== null) {
                $timer->sleep($sleep);
            } else {
                usleep((int) ($sleep * 1000000));
            }
        }
    }
}
