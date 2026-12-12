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
use Throwable;

use function class_exists;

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
     */
    public function make(): HttpClientInterface
    {
        $driver = (string) $this->getConfig('http.client', 'auto');

        return match ($driver) {
            'larmias', 'native' => $this->native(),
            'guzzle' => $this->guzzle(),
            'curl' => $this->curl(),
            'auto' => $this->supported() ? $this->native() : $this->curl(),
            default => throw new AiException("Unsupported AI http client [{$driver}]."),
        };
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
            $this->container->get(ChannelFactoryInterface::class)->make(1);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    protected function native(): HttpClientInterface
    {
        if (! $this->supported()) {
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
}
