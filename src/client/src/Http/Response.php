<?php

declare(strict_types=1);

namespace Larmias\Client\Http;

use Larmias\Http\Message\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

use function implode;
use function is_array;

class Response implements ResponseInterface
{
    protected string $protocolVersion = '1.1';

    protected int $statusCode = 200;

    protected string $reasonPhrase = '';

    /** @var array<string, array<int, string>> */
    protected array $headers = [];

    protected StreamInterface $body;

    /**
     * @param array<string, string|string[]> $headers
     */
    public function __construct(int $statusCode = 200, array $headers = [], string $body = '', string $version = '1.1', ?string $reasonPhrase = null)
    {
        $this->statusCode = $statusCode;
        $this->protocolVersion = $version;
        $this->body = Stream::create($body);
        $this->reasonPhrase = $reasonPhrase ?? $this->getDefaultReasonPhrase($statusCode);

        foreach ($headers as $name => $value) {
            $name = $this->headerName((string) $name) ?? $name;
            $this->headers[$name] = array_merge($this->headers[$name] ?? [], (array) $value);
        }
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function withStatus($code, $reasonPhrase = ''): self
    {
        $new = clone $this;
        $new->statusCode = $code;
        $new->reasonPhrase = $reasonPhrase ?: $this->getDefaultReasonPhrase($code);
        return $new;
    }

    public function getReasonPhrase(): string
    {
        return $this->reasonPhrase;
    }

    public function getProtocolVersion(): string
    {
        return $this->protocolVersion;
    }

    public function withProtocolVersion($version): self
    {
        $new = clone $this;
        $new->protocolVersion = $version;
        return $new;
    }

    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function hasHeader($name): bool
    {
        return $this->headerName($name) !== null;
    }

    public function getHeader($name): array
    {
        return $this->headers[$this->headerName($name)] ?? [];
    }

    public function getHeaderLine($name): string
    {
        return implode(', ', $this->getHeader($name));
    }

    public function withHeader($name, $value): self
    {
        $new = clone $this;
        $new->headers[$this->headerName($name) ?? $name] = is_array($value) ? $value : [$value];
        return $new;
    }

    public function withAddedHeader($name, $value): self
    {
        $new = clone $this;
        $new->headers[$this->headerName($name) ?? $name] = array_merge($this->getHeader($name), (array) $value);
        return $new;
    }

    public function withoutHeader($name): self
    {
        $new = clone $this;
        unset($new->headers[$this->headerName($name)]);
        return $new;
    }

    public function getBody(): StreamInterface
    {
        return $this->body;
    }

    public function withBody(StreamInterface $body): self
    {
        $new = clone $this;
        $new->body = $body;
        return $new;
    }

    protected function getDefaultReasonPhrase(int $statusCode): string
    {
        $phrases = [
            100 => 'Continue',
            101 => 'Switching Protocols',
            200 => 'OK',
            201 => 'Created',
            202 => 'Accepted',
            203 => 'Non-Authoritative Information',
            204 => 'No Content',
            205 => 'Reset Content',
            206 => 'Partial Content',
            300 => 'Multiple Choices',
            301 => 'Moved Permanently',
            302 => 'Found',
            303 => 'See Other',
            304 => 'Not Modified',
            307 => 'Temporary Redirect',
            400 => 'Bad Request',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            406 => 'Not Acceptable',
            408 => 'Request Timeout',
            409 => 'Conflict',
            410 => 'Gone',
            411 => 'Length Required',
            413 => 'Payload Too Large',
            414 => 'URI Too Long',
            415 => 'Unsupported Media Type',
            422 => 'Unprocessable Entity',
            429 => 'Too Many Requests',
            500 => 'Internal Server Error',
            501 => 'Not Implemented',
            502 => 'Bad Gateway',
            503 => 'Service Unavailable',
            504 => 'Gateway Timeout',
            505 => 'HTTP Version Not Supported',
        ];

        return $phrases[$statusCode] ?? 'Unknown';
    }

    private function headerName(string $name): ?string
    {
        foreach (array_keys($this->headers) as $key) {
            if (strcasecmp((string) $key, $name) === 0) {
                return (string) $key;
            }
        }
        return null;
    }
}
