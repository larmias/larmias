<?php

declare(strict_types=1);

namespace Larmias\Middleware;

use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\CoreMiddlewareInterface;
use Larmias\Contracts\PipelineInterface;
use Larmias\Support\Helper;
use InvalidArgumentException;
use Closure;
use function array_merge;
use function explode;
use function array_map;
use function is_array;
use function is_string;
use function call_user_func;

class CoreMiddleware implements CoreMiddlewareInterface
{
    /**
     * @var array
     */
    protected array $queue = [];

    /**
     * @var string|null
     */
    protected ?string $type = null;

    /**
     * @var array
     */
    protected array $globalMiddleware = [];

    /**
     * @param ContainerInterface $container
     * @param ConfigInterface $config
     */
    public function __construct(protected ContainerInterface $container, protected ConfigInterface $config)
    {
        if ($this->type !== null) {
            $this->import($this->globalMiddleware = (array)$this->config->get('middleware.' . $this->type, []));
        }
    }

    /**
     * 导入中间件
     * @param array $middleware
     * @return CoreMiddlewareInterface
     */
    public function import(array $middleware): CoreMiddlewareInterface
    {
        foreach ($middleware as $item => $priority) {
            $result = $this->buildPriorityMiddleware($item, $priority);
            $this->push($result['middleware'], $result['priority']);
        }

        return $this;
    }

    /**
     * 设置中间件
     * @param array $middleware
     * @return CoreMiddlewareInterface
     */
    public function set(array $middleware): CoreMiddlewareInterface
    {
        $list = array_merge($this->globalMiddleware, $middleware);
        $queue = [];
        foreach ($list as $item => $priority) {
            $result = $this->buildPriorityMiddleware($item, $priority);
            $middleware = $this->build($result['middleware']);
            $queue[] = ['middleware' => $middleware, 'priority' => $result['priority']];
        }
        $this->queue = $queue;
        return $this;
    }

    /**
     * 添加中间件到尾部
     * @param string|Closure $middleware
     * @param int $priority
     * @return CoreMiddlewareInterface
     */
    public function push(string|Closure $middleware, int $priority = self::DEFAULT_PRIORITY): CoreMiddlewareInterface
    {
        $middleware = $this->build($middleware);
        $this->queue[] = ['middleware' => $middleware, 'priority' => $priority];
        return $this;
    }

    /**
     * 构建中间件
     * @param string|Closure $middleware
     * @return array
     */
    protected function build(string|Closure $middleware): array
    {
        $args = [];
        if ($middleware instanceof Closure) {
            return [$middleware, $args];
        }

        $call = explode(':', $middleware, 2);
        $middleware = $call[0];
        $arguments = $call[1] ?? null;
        $aliasMiddleware = $this->config->get('middleware.alias.' . $middleware);
        if ($aliasMiddleware !== null) {
            if (!is_string($aliasMiddleware)) {
                throw new InvalidArgumentException("Middleware alias [{$middleware}] must be a string.");
            }
            $alias = explode(':', $aliasMiddleware, 2);
            $middleware = $alias[0];
            $arguments ??= $alias[1] ?? null;
        }

        if ($arguments !== null) {
            $args = explode(',', $arguments);
        }
        return [[$middleware, $this->getProcessName()], $args];
    }

    /**
     * 调度中间件
     * @param mixed $passable
     * @param Closure $handler
     * @return mixed
     */
    public function dispatch(mixed $passable, Closure $handler): mixed
    {
        if (empty($this->queue)) {
            return $handler($passable);
        }

        return $this->pipeline()->send($passable)->then($handler);
    }

    /**
     * 管道调度.
     * @return PipelineInterface
     */
    protected function pipeline(): PipelineInterface
    {
        return $this->makePipeline()->through(array_map(function ($middleware) {
            return function ($request, $next) use ($middleware) {
                [$call, $params] = $middleware;
                if (is_array($call) && is_string($call[0])) {
                    $call = [$this->container->make($call[0]), $call[1]];
                }
                return call_user_func($call, $request, $this->wrapHandler($next), ...$params);
            };
        }, $this->all()));
    }

    /**
     * @return PipelineInterface
     */
    protected function makePipeline(): PipelineInterface
    {
        /** @var PipelineInterface $pipeline */
        $pipeline = $this->container->make(PipelineInterface::class, [], true);
        return $pipeline;
    }

    /**
     * @param Closure $handler
     * @return mixed
     */
    protected function wrapHandler(Closure $handler): mixed
    {
        return $handler;
    }

    /**
     * @return string
     */
    protected function getProcessName(): string
    {
        return 'process';
    }

    protected function buildPriorityMiddleware(mixed $middleware, mixed $priority): array
    {
        if ($priority instanceof PriorityMiddleware) {
            $middleware = $priority->middleware;
            $priority = $priority->priority;
        } else if (is_int($middleware)) {
            $middleware = $priority;
            $priority = self::DEFAULT_PRIORITY;
        }

        return ['middleware' => $middleware, 'priority' => $priority];
    }

    /**
     * @return array
     */
    public function all(): array
    {
        return array_column(Helper::uSort($this->queue, 'priority'), 'middleware');
    }
}
