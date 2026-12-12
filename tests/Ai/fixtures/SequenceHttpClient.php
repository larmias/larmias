<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use NeuronAI\Exceptions\HttpException;
use NeuronAI\HttpClient\HttpClientInterface;
use NeuronAI\HttpClient\HttpRequest;
use NeuronAI\HttpClient\HttpResponse;
use NeuronAI\HttpClient\StreamInterface;
use Throwable;

use function array_shift;

/**
 * 按队列返回响应或异常的 HTTP 客户端替身.
 */
final class SequenceHttpClient implements HttpClientInterface
{
    /**
     * @var array<int, HttpResponse|Throwable>
     */
    public array $outcomes = [];

    public int $requests = 0;

    public int $streams = 0;

    public function request(HttpRequest $request): HttpResponse
    {
        ++$this->requests;
        $outcome = array_shift($this->outcomes);

        if ($outcome instanceof Throwable) {
            throw $outcome;
        }

        return $outcome instanceof HttpResponse ? $outcome : new HttpResponse(200, 'ok');
    }

    public function stream(HttpRequest $request): StreamInterface
    {
        ++$this->streams;

        throw new HttpException('stream failed');
    }
}
