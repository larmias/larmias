<?php

declare(strict_types=1);

namespace Larmias\Ai\Http;

use Larmias\Client\Http\Response as ClientResponse;
use Larmias\Client\Http\SseEvent;
use Larmias\Client\HttpClient;
use Larmias\Contracts\Coroutine\ChannelInterface;
use NeuronAI\Exceptions\HttpException;
use NeuronAI\HttpClient\HttpRequest;
use NeuronAI\HttpClient\HttpResponse;
use NeuronAI\HttpClient\StreamInterface;

use function is_string;
use function strpos;
use function substr;

/**
 * 把框架的推送式 SSE 回调转换成 neuron 需要的拉取式流。
 *
 * 事件循环回调只负责写入缓冲区并向通道投递唤醒信号，
 * 真正的读取发生在消费者协程中，避免回调里阻塞事件循环。
 */
class LarmiasStream implements StreamInterface
{
    /**
     * 等待数据的单次超时时间（秒），同时决定传输层关闭的发现延迟
     */
    protected const POP_TIMEOUT = 0.1;

    protected string $buffer = '';

    protected bool $eof = false;

    protected int $statusCode = 0;

    /**
     * @var array<string, string|string[]>
     */
    protected array $headers = [];

    protected bool $failed = false;

    protected string $errorBody = '';

    public function __construct(
        protected HttpRequest $request,
        protected HttpClient $client,
        protected ChannelInterface $channel,
    ) {
    }

    public function eof(): bool
    {
        if ($this->buffer !== '') {
            return false;
        }

        if ($this->eof) {
            return true;
        }

        $this->fill();

        return $this->buffer === '' && $this->eof;
    }

    public function read(int $length): string
    {
        if ($this->buffer === '' && ! $this->eof) {
            $this->fill();
        }

        if ($this->buffer === '') {
            return '';
        }

        $chunk = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, $length);

        return $chunk;
    }

    public function readLine(): string
    {
        while (($pos = strpos($this->buffer, "\n")) === false) {
            if ($this->eof) {
                $line = $this->buffer;
                $this->buffer = '';

                return $line;
            }

            $this->fill(strlen($this->buffer));
        }

        $line = substr($this->buffer, 0, $pos + 1);
        $this->buffer = substr($this->buffer, $pos + 1);

        return $line;
    }

    public function close(): void
    {
        $this->eof = true;
        $this->buffer = '';
        $this->channel->close();
        $this->client->close();
    }

    /**
     * 接收框架 HTTP 客户端推送的事件.
     */
    public function write(mixed $event): void
    {
        if ($event instanceof ClientResponse) {
            $this->statusCode = $event->getStatusCode();
            $this->headers = $event->getHeaders();
            $this->failed = $this->statusCode >= 400;

            return;
        }

        if ($event instanceof SseEvent) {
            $this->push('data: ' . $event->getData() . "\n\n");

            return;
        }

        if (is_string($event)) {
            $this->push($event);
        }
    }

    /**
     * 写入数据并唤醒等待中的消费者.
     */
    protected function push(string $data): void
    {
        if ($this->failed) {
            $this->errorBody .= $data;

            return;
        }

        $this->buffer .= $data;

        // 通道只承担唤醒作用，缓冲区已持有数据，满了也不必等待
        $this->channel->push(true, 0.001);
    }

    /**
     * 等待数据到达.
     */
    protected function fill(int $available = 0): void
    {
        while (strlen($this->buffer) <= $available && ! $this->eof) {
            $this->channel->pop(self::POP_TIMEOUT);

            if (! $this->isAlive()) {
                $this->finish();
            }
        }
    }

    /**
     * 传输层是否仍然存活.
     */
    protected function isAlive(): bool
    {
        $client = $this->client->getClient();

        return $client !== null && $client->isConnected();
    }

    /**
     * 标记流已结束，错误响应在此抛出.
     */
    protected function finish(): void
    {
        if ($this->eof) {
            return;
        }

        $this->eof = true;

        if ($this->failed) {
            throw HttpException::statusError(
                $this->request,
                new HttpResponse($this->statusCode, $this->errorBody, $this->headers)
            );
        }
    }
}
