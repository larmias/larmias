<?php

declare(strict_types=1);

namespace LarmiasTest\WebSocketServer\Stub;

use Larmias\Contracts\Http\RequestInterface;

use function http_build_query;

class FakeRequest implements RequestInterface
{
    public function __construct(protected array $query = [])
    {
    }

    public function header(?string $key = null, mixed $default = null): mixed
    {
        return $key === null ? [] : $default;
    }

    public function query(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->query;
        }
        return $this->query[$key] ?? $default;
    }

    public function post(?string $key = null, mixed $default = null): mixed
    {
        return $key === null ? [] : $default;
    }

    public function server(?string $key = null, mixed $default = null): mixed
    {
        return $key === null ? [] : $default;
    }

    public function cookie(?string $key = null, mixed $default = null): mixed
    {
        return $key === null ? [] : $default;
    }

    public function session(?string $key = null, mixed $default = null): mixed
    {
        return $key === null ? [] : $default;
    }

    public function file(?string $name = null): ?array
    {
        return null;
    }

    public function rawHeader(): string
    {
        return '';
    }

    public function rawBody(): string
    {
        return '';
    }

    public function method(): string
    {
        return 'GET';
    }

    public function uri(): string
    {
        return '/socket.io/';
    }

    public function schema(): string
    {
        return 'http';
    }

    public function protocolVersion(): string
    {
        return '1.1';
    }

    public function queryString(): string
    {
        return http_build_query($this->query);
    }

    public function path(): string
    {
        return '/socket.io/';
    }
}
