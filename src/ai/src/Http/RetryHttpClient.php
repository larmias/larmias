<?php

declare(strict_types=1);

namespace Larmias\Ai\Http;

use Larmias\Client\Runtime;
use NeuronAI\Exceptions\HttpException;
use NeuronAI\HttpClient\HttpClientInterface;
use NeuronAI\HttpClient\HttpRequest;
use NeuronAI\HttpClient\HttpResponse;
use NeuronAI\HttpClient\StreamInterface;
use Psr\Log\LoggerInterface;

use function in_array;
use function is_numeric;
use function max;
use function microtime;
use function min;
use function sprintf;
use function strtotime;
use function strtoupper;
use function time;
use function usleep;

/**
 * 非流式请求的重试装饰器：按状态码与网络错误退避重试.
 *
 * 流式响应一旦开始输出就无法安全重放，因此只包装 request()。
 * 默认只重试幂等方法：POST 之类的请求在「已发出但响应丢失」时重试会让副作用重复执行
 * （远端工具重复调用、模型重复计费），需要时由调用方显式放行。
 */
class RetryHttpClient implements HttpClientInterface
{
    /**
     * 默认可重试的方法：重复执行不会产生额外副作用.
     */
    public const IDEMPOTENT_METHODS = ['GET', 'PUT', 'DELETE'];

    /**
     * @param array<int, int> $statuses
     * @param array<int, string> $methods 允许重试的请求方法
     * @param float $budget 单次 request() 的总等待预算（秒），0 表示不限制
     */
    public function __construct(
        protected HttpClientInterface $client,
        protected int $times = 0,
        protected float $delay = 0.5,
        protected float $maxDelay = 8.0,
        protected array $statuses = [429, 500, 502, 503, 504],
        protected ?LoggerInterface $logger = null,
        protected array $methods = self::IDEMPOTENT_METHODS,
        protected float $budget = 0.0,
    ) {
    }

    public function request(HttpRequest $request): HttpResponse
    {
        $attempt = 0;
        $startedAt = microtime(true);

        while (true) {
            try {
                return $this->client->request($request);
            } catch (HttpException $e) {
                if ($attempt >= $this->times || ! $this->retryable($e, $request)) {
                    throw $e;
                }

                $seconds = $this->backoff($attempt, $e);

                // 预算用尽就不再重试，避免多次重试把单次请求的等待叠加得很长
                if ($this->budget > 0 && (microtime(true) - $startedAt) + $seconds > $this->budget) {
                    throw $e;
                }

                $this->logger?->warning(sprintf(
                    'AI HTTP request failed (retry %d/%d in %.2fs): %s',
                    $attempt + 1,
                    $this->times,
                    $seconds,
                    $e->getMessage()
                ));

                $this->sleep($seconds);
                ++$attempt;
            }
        }
    }

    public function stream(HttpRequest $request): StreamInterface
    {
        return $this->client->stream($request);
    }

    /**
     * 只重试允许的方法；无响应的网络错误按可重试处理，状态码只重试配置中的值.
     */
    protected function retryable(HttpException $e, HttpRequest $request): bool
    {
        if (! in_array(strtoupper($request->method->value), $this->methods, true)) {
            return false;
        }

        return $e->response === null || in_array($e->response->statusCode, $this->statuses, true);
    }

    /**
     * 上游给了 Retry-After 就按它的指示等待，否则按指数退避.
     */
    protected function backoff(int $attempt, HttpException $e): float
    {
        $retryAfter = $this->retryAfter($e);

        if ($retryAfter !== null) {
            return $retryAfter;
        }

        return min($this->maxDelay, $this->delay * (2 ** $attempt));
    }

    protected function retryAfter(HttpException $e): ?float
    {
        $header = $e->response?->header('Retry-After');

        if ($header === null || $header === '') {
            return null;
        }

        if (is_numeric($header)) {
            return max(0.0, (float) $header);
        }

        $at = strtotime($header);

        return $at === false ? null : max(0.0, (float) ($at - time()));
    }

    protected function sleep(float $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }

        // 事件循环内让出协程；纯 CLI 没有定时器时退化为进程内等待
        if (Runtime::getTimer() !== null) {
            Runtime::sleep($seconds);

            return;
        }

        usleep((int) ($seconds * 1000000));
    }
}
