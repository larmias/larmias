<?php

declare(strict_types=1);

namespace Larmias\Ai\Http;

use GuzzleHttp\HandlerStack;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Client\HttpClient as Client;
use Larmias\Client\Runtime;
use Larmias\Contracts\Client\Http\ClientFactoryInterface;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Guzzle\Handler\CoroutineHandler;
use NeuronAI\HttpClient\Curl\CurlHttpClient;
use NeuronAI\HttpClient\Guzzle\GuzzleHttpClient;
use NeuronAI\HttpClient\HttpClientInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use function array_map;
use function class_exists;
use function strtoupper;

/**
 * 依据配置与当前运行环境选择 HTTP 客户端实现。
 */
class HttpClientFactory
{
    public function __construct(protected ContainerInterface $container, protected ConfigInterface $config)
    {
    }

    /**
     * 创建 HTTP 客户端.
     *
     * @param bool $retry 是否按配置包装重试；MCP 传输必须关闭，工具调用重复执行会产生副作用
     */
    public function make(bool $retry = true): HttpClientInterface
    {
        $driver = (string) $this->getConfig('http.client', 'auto');
        // 探测一次即可：auto 分支与 native() 都会用到，重复探测会多建一个 channel
        $supported = $this->supported();

        $client = match ($driver) {
            'larmias', 'native' => $this->native($supported),
            'guzzle' => $this->guzzle(),
            'curl' => $this->curl(),
            'auto' => $supported ? $this->native($supported) : $this->curl(),
            default => throw new AiException("Unsupported AI http client [{$driver}]."),
        };

        return $retry ? $this->retry($client) : $client;
    }

    /**
     * 当前环境是否支持协程流式请求
     */
    public function supported(): bool
    {
        if (! class_exists(Client::class) || Runtime::getEventLoop() === null) {
            return false;
        }

        // 框架的流式请求必须在协程里并且要有定时器，否则等待响应头会退化成忙等
        if (! Runtime::isCo() || Runtime::getTimer() === null) {
            return false;
        }

        if (! $this->container->has(ChannelFactoryInterface::class)) {
            return false;
        }

        try {
            // 探测用的 channel 用完即关，避免在常驻进程里堆积
            $this->container->get(ChannelFactoryInterface::class)->make(1)->close();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    protected function native(bool $supported): HttpClientInterface
    {
        if (! $supported) {
            throw new AiException('The larmias http client requires an event loop and channel support.');
        }

        return new HttpClient(
            $this->container->get(ChannelFactoryInterface::class),
            (array) $this->getConfig('http.headers', []),
            (float) $this->getConfig('http.timeout', 120),
            (float) $this->getConfig('http.connect_timeout', 10),
        );
    }

    protected function curl(): HttpClientInterface
    {
        return new CurlHttpClient(
            (array) $this->getConfig('http.headers', []),
            (float) $this->getConfig('http.timeout', 120),
            (float) $this->getConfig('http.connect_timeout', 10)
        );
    }

    protected function guzzle(): HttpClientInterface
    {
        if (! class_exists(GuzzleHttpClient::class)) {
            throw new AiException('The guzzle http client requires guzzlehttp/guzzle.');
        }

        return new GuzzleHttpClient(
            (array) $this->getConfig('http.headers', []),
            (float) $this->getConfig('http.timeout', 120),
            (float) $this->getConfig('http.connect_timeout', 10),
            $this->handlerStack(),
        );
    }

    /**
     * 有协程处理器时优先复用框架的 guzzle 适配.
     */
    protected function handlerStack(): ?HandlerStack
    {
        if (! class_exists(CoroutineHandler::class) || ! $this->container->has(ClientFactoryInterface::class)) {
            return null;
        }

        return HandlerStack::create($this->container->make(CoroutineHandler::class));
    }

    protected function getConfig(string $key, mixed $default = null): mixed
    {
        return $this->config->get('ai.' . $key, $default);
    }

    /**
     * times 为 0 时不包装，保持零开销.
     */
    protected function retry(HttpClientInterface $client): HttpClientInterface
    {
        $times = (int) $this->getConfig('http.retry.times', 0);

        if ($times <= 0) {
            return $client;
        }

        $statuses = (array) $this->getConfig('http.retry.statuses', [429, 500, 502, 503, 504]);
        $methods = (array) $this->getConfig('http.retry.methods', RetryHttpClient::IDEMPOTENT_METHODS);

        return new RetryHttpClient(
            $client,
            $times,
            (float) $this->getConfig('http.retry.delay', 0.5),
            (float) $this->getConfig('http.retry.max_delay', 8),
            array_map(static fn (mixed $status): int => (int) $status, $statuses),
            $this->logger(),
            array_map(static fn (mixed $method): string => strtoupper((string) $method), $methods),
            (float) $this->getConfig('http.retry.budget', 0),
        );
    }

    protected function logger(): ?LoggerInterface
    {
        if (! $this->container->has(LoggerInterface::class) && ! $this->container->exists(LoggerInterface::class)) {
            return null;
        }

        $logger = $this->container->get(LoggerInterface::class);

        return $logger instanceof LoggerInterface ? $logger : null;
    }
}
