<?php

declare(strict_types=1);

namespace Larmias\Engine\WorkerMan\Http;

use Larmias\Contracts\Http\ResponseInterface;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Chunk;
use Workerman\Protocols\Http\Response as WorkerResponse;
use function array_map;
use function explode;
use function implode;
use function is_array;
use function is_null;
use function is_string;
use function strtolower;
use function trim;

class Response implements ResponseInterface
{
    /** @var int */
    protected const MODE_NONE = 0;

    /** @var int */
    protected const MODE_CHUNK = 1;

    /** @var int */
    protected const MODE_SSE = 2;

    /**
     * 当前写出模式：普通响应 / 分块传输 / SSE
     * @var int
     */
    protected int $writeMode = self::MODE_NONE;

    /**
     * @param TcpConnection $connection
     * @param WorkerResponse|null $response
     */
    public function __construct(protected TcpConnection $connection, protected ?WorkerResponse $response = null)
    {
        if (is_null($this->response)) {
            $this->response = new WorkerResponse();
        }
    }

    public function header(string $name, mixed $value): ResponseInterface
    {
        if (is_array($value)) {
            // Workerman 不支持同名多值响应头，退化为逗号合并，避免 "Array" 字面量
            $value = implode(', ', array_map(static fn (mixed $item): string => (string) $item, $value));
        }

        $this->response->header($name, (string)$value);
        return $this;
    }

    public function withHeaders(array $headers): ResponseInterface
    {
        $this->response->withHeaders($headers);
        return $this;
    }

    public function withoutHeader(string $name): ResponseInterface
    {
        $this->response->withoutHeader($name);
        return $this;
    }

    public function hasHeader(string $name): bool
    {
        return $this->findHeader($name) !== null;
    }

    public function getHeader(string $name, mixed $default = null): string|array
    {
        $value = $this->findHeader($name);
        if ($value !== null) {
            return $value;
        }

        return is_array($default) ? $default : (string)$default;
    }

    public function getHeaders(): array
    {
        return $this->response->getHeaders();
    }

    public function status(int $statusCode, ?string $reason = null): ResponseInterface
    {
        $this->response->withStatus($statusCode, $reason);
        return $this;
    }

    public function getStatusCode(): int
    {
        return $this->response->getStatusCode();
    }

    public function getReason(): ?string
    {
        return $this->response->getReasonPhrase();
    }

    public function cookie(string $name, string $value = '', int $expire = 0, string $path = '/', string $domain = '', bool $secure = false, bool $httpOnly = true, ?string $sameSite = null): self
    {
        $maxAge = $expire !== 0 ? $expire - time() : null;
        $this->response->cookie($name, $value, $maxAge, $path, $domain, $secure, $httpOnly, (string)$sameSite);
        return $this;
    }

    public function write(string $data): bool
    {
        if ($this->writeMode === self::MODE_SSE) {
            return $this->connection->send($data, true) !== false;
        }

        if ($this->writeMode === self::MODE_NONE && $this->hasEventStream()) {
            $this->writeMode = self::MODE_SSE;
            $this->normalizeEventStreamHeader();
            $this->connection->send((string)$this->response, true);
            return $this->connection->send($data, true) !== false;
        }

        if ($this->writeMode === self::MODE_NONE) {
            if (!$this->hasHeader('Transfer-Encoding')) {
                $this->response->withHeader('Transfer-Encoding', 'chunked');
            }
            $this->connection->send($this->response);
            $this->writeMode = self::MODE_CHUNK;
        }

        return $this->connection->send(new Chunk($data)) !== false;
    }

    public function sendFile(string $file, int $offset = 0, int $length = 0): void
    {
        $this->response->withFile($file, $offset, $length);
        $this->end();
    }

    public function end(string $data = ''): void
    {
        if ($this->writeMode === self::MODE_SSE) {
            if ($data !== '') {
                $this->connection->send($data, true);
            }
            $this->connection->close();
            return;
        }

        if ($this->writeMode === self::MODE_CHUNK) {
            // 分块模式下 end 携带的数据也要作为最后一个数据块发送
            if ($data !== '') {
                $this->connection->send(new Chunk($data));
            }
            $this->connection->send(new Chunk(''));
            return;
        }

        $this->connection->send($this->response->withBody($data));
    }

    /**
     * 大小写不敏感地查找响应头
     * @param string $name
     * @return string|array|null
     */
    protected function findHeader(string $name): string|array|null
    {
        $target = strtolower($name);
        foreach ($this->response->getHeaders() as $key => $value) {
            if (strtolower((string)$key) === $target) {
                return is_array($value) ? $value : (string)$value;
            }
        }

        return null;
    }

    /**
     * Workerman 只在 Content-Type 精确等于 text/event-stream 时按 SSE 处理，这里做归一化
     * @return void
     */
    protected function normalizeEventStreamHeader(): void
    {
        foreach ($this->response->getHeaders() as $key => $value) {
            if (strtolower((string)$key) === 'content-type') {
                $this->response->withoutHeader((string)$key);
            }
        }
        $this->response->header('Content-Type', 'text/event-stream');
    }

    /**
     * @return bool
     */
    protected function hasEventStream(): bool
    {
        $contentType = $this->findHeader('Content-Type');
        if (!is_string($contentType)) {
            return false;
        }

        return strtolower(trim(explode(';', $contentType, 2)[0])) === 'text/event-stream';
    }
}
