<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole\Http;

use Larmias\Contracts\Http\RequestInterface;
use Larmias\Codec\Json;
use RuntimeException;
use Swoole\Http\Request as SwooleRequest;
use function Larmias\Collection\data_get;
use function strstr;
use function strtolower;
use function explode;
use function is_string;
use function parse_url;
use const PHP_URL_PATH;

class Request implements RequestInterface
{
    /**
     * @param SwooleRequest $request
     */
    public function __construct(protected SwooleRequest $request)
    {
    }

    /**
     * {@inheritdoc}
     */
    public function header(?string $key = null, mixed $default = null): mixed
    {
        return data_get($this->request->header, $key, $default);
    }

    /**
     * {@inheritdoc}
     */
    public function query(?string $key = null, mixed $default = null): mixed
    {
        return data_get($this->request->get, $key, $default);
    }

    /**
     * {@inheritdoc}
     */
    public function post(?string $key = null, mixed $default = null): mixed
    {
        $rawContentType = (string)$this->header('content-type');
        $contentType = '';
        if ($rawContentType) {
            if (($pos = strpos($rawContentType, ';')) !== false) {
                $contentType = strtolower(trim(substr($rawContentType, 0, $pos)));
            } else {
                $contentType = strtolower(trim($rawContentType));
            }
        }

        if ($contentType === 'application/json') {
            try {
                $data = Json::decode($this->rawBody() ?: '[]');
            } catch (\InvalidArgumentException) {
                $data = [];
            }
        } else {
            $data = $this->request->post;
        }

        return data_get($data, $key, $default);
    }

    /**
     * {@inheritdoc}
     */
    public function server(?string $key = null, mixed $default = null): mixed
    {
        return data_get($this->request->server, $key, $default);
    }

    /**
     * {@inheritdoc}
     */
    public function cookie(?string $key = null, mixed $default = null): mixed
    {
        return data_get($this->request->cookie, $key, $default);
    }

    /**
     * {@inheritdoc}
     */
    public function session(?string $key = null, mixed $default = null): mixed
    {
        throw new RuntimeException(__FUNCTION__ . ' not implement.');
    }

    /**
     * {@inheritdoc}
     */
    public function file(?string $name = null): ?array
    {
        return $name ? ($this->request->files[$name] ?? null) : $this->request->files;
    }

    /**
     * {@inheritdoc}
     */
    public function rawHeader(): string
    {
        $data = $this->request->getData();
        if (!is_string($data) || $data === '') {
            return '';
        }

        $header = strstr($data, "\r\n\r\n", true);
        return is_string($header) ? $header : $data;
    }

    /**
     * {@inheritdoc}
     */
    public function rawBody(): string
    {
        $content = $this->request->getContent();
        return is_string($content) ? $content : '';
    }

    /**
     * {@inheritdoc}
     */
    public function method(): string
    {
        $method = $this->request->getMethod();
        return is_string($method) ? $method : '';
    }

    /**
     * {@inheritdoc}
     */
    public function uri(): string
    {
        $queryString = $this->queryString();
        return $this->path() . (empty($queryString) ? '' : '?' . $queryString);
    }

    /**
     * {@inheritdoc}
     */
    public function schema(): string
    {
        $serverProtocol = $this->server('server_protocol');
        if (!$serverProtocol) return '';
        return strtolower(explode('/', $serverProtocol)[0]);
    }

    /**
     * {@inheritdoc}
     */
    public function protocolVersion(): string
    {
        $serverProtocol = $this->server('server_protocol');
        if (!$serverProtocol) return '';
        $items = explode('/', $serverProtocol, 2);
        return strtolower($items[1] ?? '');
    }

    /**
     * {@inheritdoc}
     */
    public function queryString(): string
    {
        return $this->server('query_string', '');
    }

    /**
     * {@inheritdoc}
     */
    public function path(): string
    {
        $uri = (string)$this->server('request_uri', '');
        $path = parse_url($uri, PHP_URL_PATH);
        return is_string($path) ? $path : '';
    }
}
