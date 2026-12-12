<?php

declare(strict_types=1);

namespace Larmias\HttpServer\Handler;

use Larmias\Contracts\Http\ResponseInterface;
use Larmias\HttpServer\Contracts\SseHandlerInterface;
use Larmias\HttpServer\Message\ServerSentEvents;
use Stringable;

class SseHandler implements SseHandlerInterface
{
    protected bool $isEnd = false;

    /**
     * @param ResponseInterface $response
     */
    public function __construct(protected ResponseInterface $response)
    {
    }

    /**
     * @param string|Stringable $data
     * @return bool
     */
    public function write(string|Stringable $data): bool
    {
        // 连接已关闭时返回 false，订阅表据此摘掉死连接
        return $this->response->write((string)$data);
    }

    public function send(string|Stringable|array $data): bool
    {
        return $this->write(ServerSentEvents::make(is_array($data) ? $data : ['data' => (string)$data]));
    }

    /**
     * @param string|Stringable $data
     * @return void
     */
    public function end(string|Stringable $data = ''): void
    {
        $this->isEnd = true;
        $this->response->end((string)$data);
    }

    /**
     * @return bool
     */
    public function isEnd(): bool
    {
        return $this->isEnd;
    }
}