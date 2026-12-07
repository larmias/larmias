<?php

declare(strict_types=1);

namespace Larmias\Ai\Http;

use Larmias\Client\HttpClient as Client;
use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use NeuronAI\Exceptions\HttpException;
use NeuronAI\HttpClient\HttpClientInterface;
use NeuronAI\HttpClient\HttpRequest;
use NeuronAI\HttpClient\HttpResponse;
use NeuronAI\HttpClient\MergesHttpHeaders;
use NeuronAI\HttpClient\StreamInterface;
use stdClass;
use Throwable;

use function is_array;
use function is_resource;
use function stream_get_contents;

/**
 * 基于框架自身 HTTP 客户端与事件循环的 neuron HTTP 客户端实现。
 */
class LarmiasHttpClient implements HttpClientInterface
{
    use MergesHttpHeaders;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        protected ChannelFactoryInterface $channelFactory,
        protected array $headers = [],
        protected float $timeout = 120.0,
        protected float $connectTimeout = 10.0,
    ) {
    }

    /**
     * @throws HttpException
     */
    public function request(HttpRequest $request): HttpResponse
    {
        $client = $this->createClient($request);

        try {
            $response = $client->request($request->uri, $this->options($request));
        } catch (Throwable $e) {
            throw HttpException::networkError($request, $e->getMessage(), $e);
        }

        $result = new HttpResponse(
            $response->getStatusCode(),
            (string) $response->getBody(),
            $response->getHeaders(),
        );

        if (! $result->isSuccessful()) {
            throw HttpException::statusError($request, $result);
        }

        return $result;
    }

    /**
     * @throws HttpException
     */
    public function stream(HttpRequest $request): StreamInterface
    {
        $client = $this->createClient($request);
        $stream = new LarmiasStream($request, $client, $this->channelFactory->make(1));

        $options = $this->options($request);
        $options['stream'] = static function (mixed $event) use ($stream): void {
            $stream->write($event);
        };

        try {
            $client->request($request->uri, $options);
        } catch (Throwable $e) {
            $stream->close();

            throw HttpException::networkError($request, $e->getMessage(), $e);
        }

        return $stream;
    }

    /**
     * 每次请求使用独立连接，避免流式请求互相干扰.
     */
    protected function createClient(HttpRequest $request): Client
    {
        return new Client([
            'connect_timeout' => $this->connectTimeout,
            'timeout' => $request->timeout ?? $this->timeout,
        ]);
    }

    /**
     * 组装框架客户端的请求选项.
     * @return array<string, mixed>
     */
    protected function options(HttpRequest $request): array
    {
        $body = $request->body;

        $options = [
            'method' => $request->method->value,
            'headers' => $this->mergeRequestHeaders($this->headers, $request->headers),
            'timeout' => $request->timeout ?? $this->timeout,
        ];

        if ($request->isMultipart() && is_array($body)) {
            $options['multipart'] = $this->multipart($body);
        } elseif (is_array($body)) {
            $options['json'] = $body === [] ? new stdClass() : $body;
        } elseif ($body !== null) {
            $options['body'] = $body;
        }

        return $options;
    }

    /**
     * neuron 的分段结构转换为框架的多段上传结构.
     * @param array<int|string, mixed> $parts
     * @return array<string, mixed>
     */
    protected function multipart(array $parts): array
    {
        $files = [];
        $formData = [];

        foreach ($parts as $part) {
            $part = (array) $part;
            $name = (string) ($part['name'] ?? '');
            $contents = $part['contents'] ?? '';
            $filename = $part['filename'] ?? null;

            if ($filename === null && ! is_resource($contents)) {
                $formData[$name] = $contents;
                continue;
            }

            if (is_resource($contents)) {
                $contents = stream_get_contents($contents);
            }

            $files[$name] = [
                'name' => $filename !== null ? (string) $filename : $name,
                'content' => (string) $contents,
                'type' => (string) ($part['headers']['Content-Type'] ?? 'application/octet-stream'),
            ];
        }

        return ['files' => $files, 'form_data' => $formData];
    }
}
