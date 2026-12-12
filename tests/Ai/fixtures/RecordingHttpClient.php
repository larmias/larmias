<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use Larmias\Client\HttpClient;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * 记录请求选项、按预设结果返回的客户端替身。
 */
class RecordingHttpClient extends HttpClient
{
    public string $url = '';

    /**
     * @var array<string, mixed>
     */
    public array $sentOptions = [];

    /**
     * @param array<int, mixed> $chunks 流式请求时按顺序推给回调的数据
     */
    public function __construct(
        protected ResponseInterface|Throwable $response,
        protected array $chunks = [],
    ) {
    }

    public function request(string $url, array $options = []): ResponseInterface
    {
        $this->url = $url;
        $this->sentOptions = $options;

        if (isset($options['stream'])) {
            foreach ($this->chunks as $chunk) {
                ($options['stream'])($chunk);
            }
        }

        if ($this->response instanceof Throwable) {
            throw $this->response;
        }

        return $this->response;
    }
}
