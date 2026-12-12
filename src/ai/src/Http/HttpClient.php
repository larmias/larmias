<?php

declare(strict_types=1);

namespace Larmias\Ai\Http;

use InvalidArgumentException;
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

use function basename;
use function is_array;
use function is_resource;
use function microtime;
use function stream_get_contents;
use function stream_get_meta_data;

/**
 * 基于框架自身 HTTP 客户端与事件循环的 neuron HTTP 客户端实现。
 */
class HttpClient implements HttpClientInterface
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
        } catch (InvalidArgumentException $e) {
            // URL、请求头等参数错误属于调用方问题，不能伪装成网络错误
            throw $e;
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
        $timeout = $request->timeout ?? $this->timeout;
        // 与 neuron 自带客户端一致：超时覆盖整个传输，而不只是等待响应头
        $stream = new Stream(
            $request,
            $client,
            $this->channelFactory->make(1),
            $timeout > 0 ? microtime(true) + $timeout : 0.0,
        );

        $options = $this->options($request);
        $options['stream'] = static function (mixed $event) use ($stream): void {
            $stream->write($event);
        };

        try {
            $response = $client->request($request->uri, $options);
        } catch (InvalidArgumentException $e) {
            $stream->close();

            throw $e;
        } catch (Throwable $e) {
            $stream->close();

            throw HttpException::networkError($request, $e->getMessage(), $e);
        }

        // 响应头由 request() 返回，流式回调拿不到，错误状态必须在这里判定
        if ($response->getStatusCode() >= 400) {
            $body = $stream->drain();
            $stream->close();

            throw HttpException::statusError($request, new HttpResponse(
                $response->getStatusCode(),
                $body,
                $response->getHeaders(),
            ));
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
     * neuron 的分段结构转换为框架的多段上传结构，字段名取自数组键.
     * @param array<int|string, mixed> $parts
     * @return array<string, mixed>
     */
    protected function multipart(array $parts): array
    {
        $files = [];
        $formData = [];

        foreach ($parts as $name => $part) {
            $name = (string) $name;

            if (is_resource($part)) {
                $files[$name] = $this->filePart($name, $part, null, 'application/octet-stream');

                continue;
            }

            if (is_array($part) && isset($part['contents'])) {
                $files[$name] = $this->filePart(
                    $name,
                    $part['contents'],
                    isset($part['filename']) ? (string) $part['filename'] : null,
                    (string) ($part['headers']['Content-Type'] ?? 'application/octet-stream'),
                );

                continue;
            }

            $formData[$name] = $part;
        }

        return ['files' => $files, 'form_data' => $formData];
    }

    /**
     * @return array<string, string>
     */
    protected function filePart(string $name, mixed $contents, ?string $filename, string $type): array
    {
        if (is_resource($contents)) {
            if ($filename === null) {
                $meta = stream_get_meta_data($contents);
                $filename = isset($meta['uri']) ? basename((string) $meta['uri']) : $name;
            }

            $contents = stream_get_contents($contents);
        }

        return [
            'name' => $filename ?? $name,
            'content' => (string) $contents,
            'type' => $type,
        ];
    }
}
