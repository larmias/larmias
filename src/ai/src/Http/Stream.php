<?php

declare(strict_types=1);

namespace Larmias\Ai\Http;

use Larmias\Client\Constants;
use Larmias\Client\Http\SseEvent;
use Larmias\Client\HttpClient as Client;
use Larmias\Client\Runtime;
use Larmias\Contracts\Coroutine\ChannelInterface;
use NeuronAI\Exceptions\HttpException;
use NeuronAI\HttpClient\HttpRequest;
use NeuronAI\HttpClient\StreamInterface;
use Throwable;

use function explode;
use function implode;
use function is_string;
use function microtime;
use function strlen;
use function strpos;
use function substr;

/**
 * 把框架的推送式 SSE 回调转换成 neuron 需要的拉取式流。
 *
 * 事件循环回调只负责写入缓冲区并向通道投递唤醒信号，
 * 真正的读取发生在消费者协程中，避免回调里阻塞事件循环。
 */
class Stream implements StreamInterface
{
    /**
     * 等待数据的单次超时时间（秒），同时决定传输层关闭的发现延迟
     */
    protected const POP_TIMEOUT = 0.1;

    /**
     * drain() 单次读取的字节数.
     */
    protected const DRAIN_CHUNK = 65536;

    protected string $buffer = '';

    protected bool $eof = false;

    protected bool $closed = false;

    protected ?Throwable $error = null;

    /**
     * @param float $deadline 绝对截止时间（microtime），0 表示不限
     */
    public function __construct(
        protected HttpRequest $request,
        protected Client $client,
        protected ChannelInterface $channel,
        protected float $deadline = 0.0,
    ) {
        // 响应截断与解析失败只会以事件形式出现，不订阅就只能当成正常结束
        $this->client->on(Constants::EVENT_ERROR, function (Throwable $e): void {
            $this->error = $e;
        });
    }

    public function __destruct()
    {
        $this->close();
    }

    public function eof(): bool
    {
        if ($this->buffer !== '') {
            return false;
        }

        if (! $this->eof) {
            $this->fill();
        }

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
        $searchFrom = 0;

        while (($pos = strpos($this->buffer, "\n", $searchFrom)) === false) {
            if ($this->eof) {
                $line = $this->buffer;
                $this->buffer = '';

                return $line;
            }

            // 每个字节只扫描一次：换行查找从上次停下的位置继续
            $searchFrom = strlen($this->buffer);
            $this->fill($searchFrom);
        }

        $line = substr($this->buffer, 0, $pos + 1);
        $this->buffer = substr($this->buffer, $pos + 1);

        return $line;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->eof = true;
        $this->buffer = '';
        $this->channel->close();
        $this->client->close();
    }

    /**
     * 读尽剩余数据；传输异常时返回已经读到的部分。
     */
    public function drain(): string
    {
        $body = '';

        try {
            while (! $this->eof()) {
                $body .= $this->read(self::DRAIN_CHUNK);
            }
        } catch (HttpException) {
            // 错误响应只需要尽量拿到正文，传输异常不能覆盖状态码错误
        }

        return $body;
    }

    /**
     * 接收框架 HTTP 客户端推送的事件.
     */
    public function write(mixed $event): void
    {
        if ($event instanceof SseEvent) {
            $this->push($this->format($event));

            return;
        }

        if (is_string($event)) {
            $this->push($event);
        }
    }

    /**
     * 还原 SSE 事件块，保留解析器收集到的全部字段.
     */
    protected function format(SseEvent $event): string
    {
        $lines = [];

        if ($event->getId() !== '') {
            $lines[] = 'id: ' . $event->getId();
        }

        if ($event->getEvent() !== 'message') {
            $lines[] = 'event: ' . $event->getEvent();
        }

        foreach (explode("\n", $event->getData()) as $line) {
            $lines[] = 'data: ' . $line;
        }

        if ($event->getRetry() > 0) {
            $lines[] = 'retry: ' . $event->getRetry();
        }

        return implode("\n", $lines) . "\n\n";
    }

    /**
     * 写入数据并唤醒等待中的消费者.
     */
    protected function push(string $data): void
    {
        $this->buffer .= $data;

        // 通道只承担唤醒作用：缓冲区已持有数据，通道里已有信号时不必再等
        if ($this->channel->isFull()) {
            return;
        }

        $this->channel->push(true, 0);
    }

    /**
     * 等待数据到达.
     */
    protected function fill(int $available = 0): void
    {
        while (strlen($this->buffer) <= $available && ! $this->eof) {
            $this->wait();

            if (! $this->isAlive()) {
                $this->finish();

                continue;
            }

            $this->checkDeadline();
        }
    }

    /**
     * 等待唤醒信号；非阻塞通道会立刻返回，这时主动让出执行权避免空转.
     */
    protected function wait(): void
    {
        $started = microtime(true);
        $signal = $this->channel->pop(self::POP_TIMEOUT);

        if ($signal === false && microtime(true) - $started < self::POP_TIMEOUT / 2) {
            Runtime::sleep(self::POP_TIMEOUT);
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
     * 标记流已结束，传输层错误在此抛出.
     */
    protected function finish(): void
    {
        if ($this->eof) {
            return;
        }

        $this->eof = true;

        if ($this->error !== null) {
            throw HttpException::networkError($this->request, $this->error->getMessage(), $this->error);
        }
    }

    protected function checkDeadline(): void
    {
        if ($this->deadline <= 0 || microtime(true) < $this->deadline) {
            return;
        }

        $this->close();

        throw HttpException::networkError($this->request, 'The response stream timed out');
    }
}
