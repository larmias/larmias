<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole\Http;

use Larmias\Contracts\Http\ResponseInterface;
use Swoole\Http\Response as SwooleResponse;
use function count;
use function is_array;
use function strtolower;

class Response implements ResponseInterface
{
    /**
     * @var int
     */
    protected int $statusCode = 200;

    /**
     * @var string|null
     */
    protected ?string $reason = null;

    /**
     * @var array<string, string[]>
     */
    protected array $headers = [];

    /**
     * @param SwooleResponse $response
     */
    public function __construct(protected SwooleResponse $response)
    {
    }

    /**
     * {@inheritdoc}
     */
    public function header(string $name, mixed $value): ResponseInterface
    {
        $this->response->header($name, $value);
        foreach ((array)$value as $item) {
            $this->headers[strtolower($name)][] = (string)$item;
        }
        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function withHeaders(array $headers): ResponseInterface
    {
        foreach ($headers as $name => $value) {
            if (is_array($value)) {
                foreach ($value as $item) {
                    $this->header($name, $item);
                }
            } else {
                $this->header($name, $value);
            }
        }
        return $this;
    }

    /**
     * {@inheritdoc}
     * 注意：只能移除本地镜像，已经写入 Swoole 响应对象的头仍会发送；
     * 需要在设置响应头前规划好最终头集合。
     */
    public function withoutHeader(string $name): ResponseInterface
    {
        unset($this->headers[strtolower($name)]);
        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function hasHeader(string $name): bool
    {
        return isset($this->headers[strtolower($name)]);
    }

    /**
     * {@inheritdoc}
     */
    public function getHeader(string $name, mixed $default = null): string|array
    {
        $values = $this->headers[strtolower($name)] ?? null;
        if ($values === null) {
            return (string)$default;
        }
        return count($values) === 1 ? $values[0] : $values;
    }

    /**
     * {@inheritdoc}
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * {@inheritdoc}
     */
    public function status(int $statusCode, ?string $reason = null): ResponseInterface
    {
        $this->statusCode = $statusCode;
        $this->reason = $reason;
        $this->response->status($statusCode, (string)$reason);
        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * {@inheritdoc}
     */
    public function getReason(): ?string
    {
        return $this->reason;
    }

    /**
     * {@inheritdoc}
     */
    public function cookie(
        string $name, string $value = '', int $expire = 0, string $path = '/', string $domain = '',
        bool   $secure = false, bool $httpOnly = true, ?string $sameSite = null
    ): ResponseInterface
    {
        $this->response->cookie($name, $value, $expire, $path, $domain, $secure, $httpOnly, $sameSite ?: '');
        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function write(string $data): bool
    {
        // 连接已关闭时底层返回 false，调用方要靠它识别断连
        return $this->response->write($data);
    }

    /**
     * {@inheritdoc}
     */
    public function sendFile(string $file, int $offset = 0, int $length = 0): void
    {
        $this->response->sendfile($file, $offset, $length);
    }

    /**
     * {@inheritdoc}
     */
    public function end(string $data = ''): void
    {
        $this->response->end($data);
    }

    /**
     * @return SwooleResponse
     */
    public function getSwooleResponse(): SwooleResponse
    {
        return $this->response;
    }
}
