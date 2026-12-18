<?php

declare(strict_types=1);

namespace Larmias\Client\Http;

use RuntimeException;

use function str_ends_with;
use function strlen;
use function strpos;
use function strtolower;
use function substr;

class StreamParser
{
    /** 响应头块大小上限，防止异常服务端让客户端无限缓冲头部 */
    private const MAX_HEADER_SIZE = 65536;

    /** 未完成 SSE 事件缓冲区大小上限 */
    private const MAX_SSE_EVENT_SIZE = 1048576;

    /** chunk-size 行（含扩展）最大长度 */
    private const MAX_CHUNK_SIZE_LINE_SIZE = 4096;

    /** Trailer 单行最大长度 */
    private const MAX_TRAILER_LINE_SIZE = 8192;

    /** Trailer 区块最大总字节数 */
    private const MAX_TRAILER_SIZE = 65536;

    /** Trailer 最大行数 */
    private const MAX_TRAILER_LINES = 128;

    private string $buffer = '';

    private bool $headersParsed = false;

    private bool $chunked = false;

    private bool $isSse = false;

    private bool $complete = false;

    private bool $trailers = false;

    private int $trailerSize = 0;

    private int $trailerLines = 0;

    private ?int $chunkSize = null;

    private ?int $remaining = null;

    private ?Response $response = null;

    private string $sseLine = '';

    private bool $sseSkipLf = false;

    private int $sseEventSize = 0;

    private string $sseLastId = '';

    private bool $sseBlockHasId = false;

    private string $sseBlockId = '';

    private string $sseEventName = 'message';

    private int $sseRetry = 0;

    /** @var string[] */
    private array $sseDataLines = [];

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
        while (! $this->headersParsed) {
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
            if (! preg_match('/^HTTP\/(\d\.\d) ([0-9]{3})(?: +(.*))?$/i', array_shift($lines), $match)) {
                throw new RuntimeException('Invalid HTTP status line');
            }
            $status = (int) $match[2];
            if ($status >= 100 && $status < 200 && $status !== 101) {
                continue;
            }
            $headers = [];
            $names = [];
            foreach ($lines as $line) {
                if (! str_contains($line, ':')) {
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
            if (! $this->complete && $encoding === '' && $response->hasHeader('Content-Length')) {
                $length = $response->getHeaderLine('Content-Length');
                if (! ctype_digit($length)) {
                    throw new RuntimeException('Invalid Content-Length');
                }
                $this->remaining = (int) $length;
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
        if (! $this->complete && (! $this->headersParsed || $this->remaining !== null || $this->chunked)) {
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

    /**
     * 查找 SSE 事件块结束位置，同时兼容 LF 与 CRLF 两种分隔.
     * @return null|array{0: int, 1: int} [起始位置, 分隔符长度]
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
        if (! $this->isSse) {
            return [$data];
        }

        return $this->consumeSse($data);
    }

    /**
     * @return array<int, SseEvent|string>
     */
    private function consumeChunked(): array
    {
        $events = [];
        while (! $this->complete) {
            if ($this->trailers || $this->chunkSize === null) {
                $end = strpos($this->buffer, "\n");
                if ($end === false) {
                    $limit = $this->trailers ? self::MAX_TRAILER_LINE_SIZE : self::MAX_CHUNK_SIZE_LINE_SIZE;
                    $bufferLength = strlen($this->buffer);
                    // 行以 \r 结尾等待 \n 时允许比上限多出的这一个字节
                    $effectiveLength = $bufferLength === $limit + 1 && str_ends_with($this->buffer, "\r") ? $limit : $bufferLength;
                    if ($effectiveLength > $limit) {
                        throw new RuntimeException($this->trailers ? 'HTTP trailer line too large' : 'HTTP chunk metadata too large');
                    }
                    if ($this->trailers && $this->trailerSize + $bufferLength > self::MAX_TRAILER_SIZE) {
                        throw new RuntimeException('HTTP trailers too large');
                    }
                    break;
                }
                $lineLength = $end > 0 && $this->buffer[$end - 1] === "\r" ? $end - 1 : $end;
                if ($this->trailers) {
                    if ($lineLength > self::MAX_TRAILER_LINE_SIZE) {
                        throw new RuntimeException('HTTP trailer line too large');
                    }
                    ++$this->trailerLines;
                    $this->trailerSize += $end + 1;
                    if ($this->trailerLines > self::MAX_TRAILER_LINES || $this->trailerSize > self::MAX_TRAILER_SIZE) {
                        throw new RuntimeException('HTTP trailers too large');
                    }
                } elseif ($lineLength > self::MAX_CHUNK_SIZE_LINE_SIZE) {
                    throw new RuntimeException('HTTP chunk metadata too large');
                }
                $line = rtrim(substr($this->buffer, 0, $end), "\r");
                $this->buffer = substr($this->buffer, $end + 1);
                if ($this->trailers) {
                    $this->complete = $line === '';
                    continue;
                }
                $hex = explode(';', $line, 2)[0];
                if ($hex === '' || ! ctype_xdigit($hex) || ! is_int($size = hexdec($hex))) {
                    throw new RuntimeException('Invalid chunk size');
                }
                $this->chunkSize = $size;
                $this->trailers = $size === 0;
                if ($this->trailers) {
                    $this->trailerSize = 0;
                    $this->trailerLines = 0;
                }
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
     * 按行增量解析 SSE，兼容 CR、LF、CRLF 以及跨读取边界的 CRLF.
     * @return array<int, SseEvent>
     */
    private function consumeSse(string $data): array
    {
        $events = [];
        $length = strlen($data);
        $pos = 0;
        if ($this->sseSkipLf) {
            $this->sseSkipLf = false;
            if ($pos < $length && $data[$pos] === "\n") {
                ++$pos;
            }
        }

        while ($pos < $length) {
            $cr = strpos($data, "\r", $pos);
            $lf = strpos($data, "\n", $pos);
            if ($cr === false && $lf === false) {
                $this->appendSseLine(substr($data, $pos));
                break;
            }

            if ($cr !== false && ($lf === false || $cr < $lf)) {
                $delimiter = $cr;
                $isCr = true;
            } else {
                $delimiter = $lf;
                $isCr = false;
            }

            $this->appendSseLine(substr($data, $pos, $delimiter - $pos));
            $line = $this->sseLine;
            $this->sseLine = '';
            $this->sseEventSize += strlen($line) + 1;
            $this->checkSseSize();
            array_push($events, ...$this->handleSseLine($line));

            if ($isCr) {
                if ($delimiter + 1 < $length) {
                    $pos = $data[$delimiter + 1] === "\n" ? $delimiter + 2 : $delimiter + 1;
                } else {
                    $pos = $delimiter + 1;
                    $this->sseSkipLf = true;
                }
            } else {
                $pos = $delimiter + 1;
            }
        }

        $this->checkSseSize();

        return $events;
    }

    private function appendSseLine(string $part): void
    {
        if ($part === '') {
            return;
        }
        $this->sseLine .= $part;
        $this->checkSseSize();
    }

    private function checkSseSize(): void
    {
        if ($this->sseEventSize + strlen($this->sseLine) > self::MAX_SSE_EVENT_SIZE) {
            throw new RuntimeException('SSE event buffer exceeded maximum size');
        }
    }

    /**
     * @return array<int, SseEvent>
     */
    private function handleSseLine(string $line): array
    {
        if ($line === '') {
            return $this->dispatchSseEvent();
        }
        if (str_starts_with($line, ':')) {
            return [];
        }

        [$field, $value] = array_pad(explode(':', $line, 2), 2, '');
        if (str_starts_with($value, ' ')) {
            $value = substr($value, 1);
        }

        switch ($field) {
            case 'id':
                $this->sseBlockHasId = true;
                $this->sseBlockId = $value;
                break;
            case 'event':
                $this->sseEventName = $value;
                break;
            case 'data':
                $this->sseDataLines[] = $value;
                break;
            case 'retry':
                if (ctype_digit($value)) {
                    $this->sseRetry = (int) $value;
                }
                break;
        }

        return [];
    }

    /**
     * @return array<int, SseEvent>
     */
    private function dispatchSseEvent(): array
    {
        if ($this->sseBlockHasId) {
            $this->sseLastId = $this->sseBlockId;
        }

        $event = null;
        if ($this->sseDataLines !== []) {
            $event = new SseEvent();
            $event->setId($this->sseLastId)
                ->setEvent($this->sseEventName)
                ->setData(implode("\n", $this->sseDataLines));
            if ($this->sseRetry !== 0) {
                $event->setRetry($this->sseRetry);
            }
        }

        $this->sseBlockHasId = false;
        $this->sseBlockId = '';
        $this->sseEventName = 'message';
        $this->sseRetry = 0;
        $this->sseDataLines = [];
        $this->sseEventSize = 0;

        return $event === null ? [] : [$event];
    }
}
