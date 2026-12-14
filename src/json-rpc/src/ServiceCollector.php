<?php

declare(strict_types=1);

namespace Larmias\JsonRpc;

use InvalidArgumentException;
use Larmias\Contracts\Dispatcher\DispatcherFactoryInterface;
use Larmias\Contracts\Dispatcher\RuleInterface;
use Larmias\JsonRpc\Contracts\RequestInterface;
use Larmias\JsonRpc\Contracts\ResponseInterface;
use Larmias\JsonRpc\Contracts\ServiceCollectorInterface;
use Larmias\JsonRpc\Exceptions\JsonRpcException;
use Larmias\JsonRpc\Message\Error;
use Larmias\JsonRpc\Message\Response;
use Throwable;
use TypeError;

class ServiceCollector implements ServiceCollectorInterface
{
    /**
     * @var array<string, array{0: string, 1: string}>
     */
    protected array $callable = [];

    public function __construct(protected DispatcherFactoryInterface $dispatcherFactory)
    {
    }

    /**
     * 注册服务
     * @param array<int, array{0: string, 1: string}|string>|string $services
     */
    public function register(array|string $services): ServiceCollectorInterface
    {
        foreach ($this->normalize($services) as $service) {
            [$class, $method] = $this->parseService($service);
            $this->callable[$class . '@' . $method] = [$class, $method];
        }
        return $this;
    }

    /**
     * 注册服务类.
     * @param array<int, mixed>|string $services
     */
    public function registerService(array|string $services): ServiceCollectorInterface
    {
        foreach ((array) $services as $service) {
            if (! is_string($service) || ! class_exists($service)) {
                throw new JsonRpcException('Service class does not exist: ' . (is_string($service) ? $service : get_debug_type($service)));
            }
            foreach (get_class_methods($service) ?: [] as $method) {
                if (str_starts_with($method, '__')) {
                    continue;
                }
                $this->register([$service, $method]);
            }
        }
        return $this;
    }

    /**
     * 调度服务
     */
    public function dispatch(RequestInterface $request): ResponseInterface
    {
        $response = new Response();
        $response->setId($request->getId());
        try {
            $handler = $this->callable[$request->getMethod()] ?? null;
            if (! $handler) {
                throw new JsonRpcException('Service does not exist:' . $request->getMethod(), ErrorCode::METHOD_NOT_FOUND);
            }

            $result = $this->dispatcherFactory->make(new class($handler) implements RuleInterface {
                /**
                 * @param array{0: string, 1: string} $handler
                 */
                public function __construct(protected array $handler)
                {
                }

                /**
                 * @return array{0: string, 1: string}
                 */
                public function getHandler(): array
                {
                    return $this->handler;
                }

                /**
                 * @return array<string, mixed>
                 */
                public function getOption(?string $name = null): array
                {
                    return [];
                }
            })->dispatch($request->getParams());
            $response->setResult($result);
        } catch (Throwable $e) {
            $response->setError(new Error($this->errorCode($e), $this->errorMessage($e)));
        }

        return $response;
    }

    /**
     * @param array<int, array{0: string, 1: string}|string>|string $services
     * @return array<int, array{0: string, 1: string}|string>
     */
    protected function normalize(array|string $services): array
    {
        if (is_string($services)) {
            return [$services];
        }

        // 只有第二个元素确实是可调用方法时才按 [class, method] 解析，
        // 避免把 [ClassA, ClassB] 这样的服务类列表误判为方法对
        if ($this->isMethodPair($services) && method_exists($services[0], $services[1])) {
            return [$services];
        }

        return array_values($services);
    }

    /**
     * 类名和方法名都不含 "@"，含 "@" 的字符串一定是 Class@method 标识.
     * @param array<array-key, mixed> $service
     */
    protected function isMethodPair(array $service): bool
    {
        return count($service) === 2
            && array_is_list($service)
            && is_string($service[0])
            && is_string($service[1])
            && ! str_contains($service[0], '@')
            && ! str_contains($service[1], '@');
    }

    /**
     * @param array{0: string, 1: string}|string $service
     * @return array{0: string, 1: string}
     */
    protected function parseService(array|string $service): array
    {
        if (is_string($service)) {
            if (! str_contains($service, '@')) {
                throw new JsonRpcException('Invalid service format, expected "Class@method": ' . $service);
            }
            [$class, $method] = explode('@', $service, 2);
        } else {
            [$class, $method] = $service;
        }

        if ($class === '' || $method === '') {
            throw new JsonRpcException('Invalid service format, expected "Class@method"');
        }

        return [$class, $method];
    }

    protected function errorCode(Throwable $e): int
    {
        if ($e instanceof JsonRpcException) {
            return (int) $e->getCode();
        }

        // 参数类型/数量错误属于调用方问题（ArgumentCountError 也是 TypeError）
        if ($e instanceof TypeError) {
            return ErrorCode::INVALID_PARAMS;
        }

        if ($e instanceof InvalidArgumentException) {
            return ErrorCode::INVALID_PARAMS;
        }

        // 业务异常保留自定义错误码；无错误码时归入内部错误，避免出现规范外的 0
        $code = (int) $e->getCode();

        return $code !== 0 ? $code : ErrorCode::INTERNAL_ERROR;
    }

    protected function errorMessage(Throwable $e): string
    {
        // 语言级类型错误的消息包含类名/签名，不向客户端透出
        if ($e instanceof TypeError) {
            return 'Invalid method params';
        }

        return $e->getMessage();
    }
}
