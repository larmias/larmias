<?php

declare(strict_types=1);

namespace Larmias\HttpServer\Handler;

use Larmias\Contracts\Http\ResponseInterface;
use Larmias\HttpServer\Contracts\SseHandlerInterface;
use Larmias\HttpServer\Message\ServerSentEvents;
use Stringable;
use function is_array;

class SseHandler implements SseHandlerInterface
{
    protected bool $isEnd = false;

    protected bool $closed = false;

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
        if ($this->isEnd || $this->closed) {
            return false;
        }

        $result = $this->response->write((string)$data);
        if (!$result) {
            $this->closed = true;
        }

        return $result;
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
        if ($this->isEnd) {
            return;
        }

        $this->isEnd = true;
        $this->response->end((string)$data);
    }

    /**
     * @return bool
     */
    public function isEnd(): bool
    {
        return $this->isEnd || $this->closed;
    }
}
