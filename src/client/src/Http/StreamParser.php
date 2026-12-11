<?php

declare(strict_types=1);

namespace Larmias\Client\Http;

use RuntimeException;

class StreamParser
{
    /** 响应头块大小上限，防止异常服务端让客户端无限缓冲头部 */
    private const MAX_HEADER_SIZE = 65536;

    private string $buffer = '';
    private bool $headersParsed = false;
    private bool $chunked = false;
    private bool $isSse = false;
    private bool $complete = false;
    private bool $trailers = false;
    private ?int $chunkSize = null;
    private ?int $remaining = null;
    private string $sseBuffer = '';
    private ?Response $response = null;

    public function __construct(private bool $head = false, private bool $decodeSse = true)
    {
    }

    /** 已解析出的响应头，流式请求用它返回真实状态码与响应头 */
    public function getResponse(): ?Response
    {
        return $this->response;
    }

    /** @return array<int, Response|SseEvent|string> */
    public function push(string $data): array
    {
        $this->buffer .= $data;
        $events = [];
        while (!$this->headersParsed) {
            $end = $this->findBlockEnd($this->buffer);
            if ($end === null) {
                // 还没看到头部结束符，此时 buffer 里全是头部字节
                if (strlen($this->buffer) > self::MAX_HEADER_SIZE) {
                    throw new RuntimeException('HTTP response headers too large');
                }
                return [];
            }
            if ($end[0] > self::MAX_HEADER_SIZE) {
                throw new RuntimeException('HTTP response headers too large');
            }
            $header = substr($this->buffer, 0, $end[0]);
            $this->buffer = substr($this->buffer, $end[0] + $end[1]);
            $lines = preg_split('/\r?\n/', $header);
            if (!preg_match('/^HTTP\/(\d\.\d) ([0-9]{3})(?: +(.*))?$/i', array_shift($lines), $match)) {
                throw new RuntimeException('Invalid HTTP status line');
            }
            $status = (int)$match[2];
            if ($status >= 100 && $status < 200 && $status !== 101) {
                continue;
            }
            $headers = [];
            $names = [];
            foreach ($lines as $line) {
                if (!str_contains($line, ':')) {
                    throw new RuntimeException('Invalid HTTP header');
                }
                [$name, $value] = explode(':', $line, 2);
                $name = trim($name);
                $firstName = $names[strtolower($name)] ??= $name;
                $headers[$firstName][] = trim($value);
            }
            $response = new Response($status, $headers, '', $match[1], $match[3] ?? null);
            $this->response = $response;
            $events[] = $response;
            $this->headersParsed = true;
            $this->complete = $this->head || in_array($status, [101, 204, 304], true);
            $encoding = strtolower($response->getHeaderLine('Transfer-Encoding'));
            $this->chunked = preg_match('/(?:^|,)\s*chunked$/', $encoding) === 1;
            $this->isSse = $this->decodeSse && stripos($response->getHeaderLine('Content-Type'), 'text/event-stream') === 0;
            if (!$this->complete && $encoding === '' && $response->hasHeader('Content-Length')) {
                $length = $response->getHeaderLine('Content-Length');
                if (!ctype_digit($length)) {
                    throw new RuntimeException('Invalid Content-Length');
                }
                $this->remaining = (int)$length;
                $this->complete = $this->remaining === 0;
            }
        }

        if ($this->complete) {
            return $events;
        }
        if ($this->chunked) {
            return array_merge($events, $this->consumeChunked());
        }

        $length = min(strlen($this->buffer), $this->remaining ?? PHP_INT_MAX);
        $body = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, $length);
        if ($this->remaining !== null) {
            $this->remaining -= $length;
            $this->complete = $this->remaining === 0;
        }
        return array_merge($events, $this->emitData($body));
    }

    /** Signal a clean transport EOF, distinct from a read timeout. */
    public function finish(): void
    {
        if (!$this->complete && (!$this->headersParsed || $this->remaining !== null || $this->chunked)) {
            throw new RuntimeException('Truncated HTTP response');
        }
        $this->complete = true;
    }

    public function isComplete(): bool
    {
        return $this->complete;
    }

    public function remainingBytes(): int
    {
        return strlen($this->buffer);
    }

    private function consumeChunked(): array
    {
        $events = [];
        while (!$this->complete) {
            if ($this->trailers || $this->chunkSize === null) {
                $end = strpos($this->buffer, "\n");
                if ($end === false) {
                    break;
                }
                $line = rtrim(substr($this->buffer, 0, $end), "\r");
                $this->buffer = substr($this->buffer, $end + 1);
                if ($this->trailers) {
                    $this->complete = $line === '';
                    continue;
                }
                $hex = explode(';', $line, 2)[0];
                if ($hex === '' || !ctype_xdigit($hex) || !is_int($size = hexdec($hex))) {
                    throw new RuntimeException('Invalid chunk size');
                }
                $this->chunkSize = $size;
                $this->trailers = $size === 0;
                continue;
            }

            $size = $this->chunkSize;
            if (strlen($this->buffer) <= $size || substr($this->buffer, $size) === "\r") {
                break;
            }
            $delimiter = $this->buffer[$size] === "\n" ? 1 : 2;
            if ($delimiter === 2 && substr($this->buffer, $size, 2) !== "\r\n") {
                throw new RuntimeException('Invalid chunk delimiter');
            }
            array_push($events, ...$this->emitData(substr($this->buffer, 0, $size)));
            $this->buffer = substr($this->buffer, $size + $delimiter);
            $this->chunkSize = null;
        }
        return $events;
    }

    /**
     * 查找 SSE 事件块结束位置，同时兼容 LF 与 CRLF 两种分隔
     * @param string $buffer
     * @return array{0: int, 1: int}|null [起始位置, 分隔符长度]
     */
    protected function findBlockEnd(string $buffer): ?array
    {
        $crlf = strpos($buffer, "\r\n\r\n");
        $lf = strpos($buffer, "\n\n");

        if ($crlf === false && $lf === false) {
            return null;
        }
        // "\r\n\r\n" 本身不含连续两个 "\n"，需要分别定位后取更靠前的一个
        if ($crlf !== false && ($lf === false || $crlf < $lf)) {
            return [$crlf, 4];
        }
        return [$lf, 2];
    }

    /**
     * @return array<int, SseEvent|string>
     */
    protected function emitData(string $data): array
    {
        if ($data === '') {
            return [];
        }
        if (!$this->isSse) {
            return [$data];
        }

        $this->sseBuffer .= $data;
        $events = [];
        while (preg_match('/\r\n\r\n|\n\n|\n\r\n/', $this->sseBuffer, $match, PREG_OFFSET_CAPTURE)) {
            [$delimiter, $end] = $match[0];
            if (isset($end)) {
                $end = (int)$end;
            }
            $block = substr($this->sseBuffer, 0, $end);
            $this->sseBuffer = substr($this->sseBuffer, $end + strlen($delimiter));
            $event = $this->parseSseEvent($block);
            if ($event !== null) {
                $events[] = $event;
            }
        }
        return $events;
    }

    protected function parseSseEvent(string $block): ?SseEvent
    {
        $event = new SseEvent();
        $lines = [];
        foreach (preg_split('/\r?\n/', rtrim($block, "\r")) as $line) {
            [$field, $value] = array_pad(explode(':', $line, 2), 2, '');
            if (str_starts_with($value, ' ')) {
                $value = substr($value, 1);
            }
            switch ($field) {
                case 'id':
                    $event->setId($value);
                    break;
                case 'event':
                    $event->setEvent($value);
                    break;
                case 'data':
                    $lines[] = $value;
                    break;
                case 'retry':
                    if (ctype_digit($value)) {
                        $event->setRetry((int)$value);
                    }
                    break;
            }
        }
        return $lines === [] ? null : $event->setData(implode("\n", $lines));
    }
}
