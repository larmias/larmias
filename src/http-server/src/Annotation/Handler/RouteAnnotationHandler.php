<?php

declare(strict_types=1);

namespace Larmias\HttpServer\Annotation\Handler;

use Larmias\Contracts\CoreMiddlewareInterface;
use Larmias\HttpServer\Annotation\AutoController;
use Larmias\HttpServer\Annotation\Controller;
use Larmias\HttpServer\Annotation\DeleteMapping;
use Larmias\HttpServer\Annotation\GetMapping;
use Larmias\HttpServer\Annotation\Mapping;
use Larmias\HttpServer\Annotation\Middleware;
use Larmias\HttpServer\Annotation\PatchMapping;
use Larmias\HttpServer\Annotation\PostMapping;
use Larmias\HttpServer\Annotation\PutMapping;
use Larmias\HttpServer\Annotation\RequestMapping;
use Larmias\HttpServer\Routing\Router;
use Larmias\Middleware\PriorityMiddleware;
use Larmias\Support\Reflection\ReflectionManager;
use ReflectionException;
use ReflectionMethod;
use function array_merge;

class RouteAnnotationHandler implements RouteAnnotationHandlerInterface
{
    /**
     * @var array|array[]
     */
    protected static array $container = [
        'controller' => [],
        'routes' => [],
        'middleware' => [],
        'method_middleware' => [],
    ];

    /**
     * @return void
     * @throws ReflectionException
     */
    public function handle(): void
    {
        foreach (static::$container['controller'] as $class => $controller) {
            if ($controller instanceof AutoController) {
                $routes = static::buildClassRoutes($class);
            } else {
                $routes = static::$container['routes'][$class] ?? [];
            }

            if (empty($routes)) {
                continue;
            }

            Router::group($this->buildControllerPrefix($controller->prefix), function () use ($routes) {
                foreach ($routes as $route) {
                    $value = $route['value'][0];
                    $router = Router::rule($value->methods, $value->path, [$route['class'], $route['method']])
                        ->middleware($this->buildMiddleware(static::$container['method_middleware'][$route['class']][$route['method']] ?? []));
                    if (isset($value->options['name'])) {
                        $router->name($value->options['name']);
                    }
                }
            })->middleware($this->buildMiddleware($controller->middleware))
                ->middleware($this->buildMiddleware(static::$container['middleware'][$class] ?? []));
        }
    }

    /**
     * @param string $prefix
     * @return string
     */
    public function buildControllerPrefix(string $prefix): string
    {
        return $prefix;
    }

    /**
     * @param array $param
     * @return void
     */
    public function collect(array $param): void
    {
        switch ($param['type']) {
            case 'class':
                $this->collectClass($param);
                break;
            case 'method':
                $this->collectMethod($param);
                break;
        }
    }

    /**
     * @param array $param
     * @return void
     */
    protected function collectClass(array $param): void
    {
        switch ($param['annotation']) {
            case AutoController::class:
            case Controller::class:
                static::$container['controller'][$param['class']] = $param['value'][0];
                break;
            case Middleware::class:
            case PriorityMiddleware::class:
                if (!isset(static::$container['middleware'][$param['class']])) {
                    static::$container['middleware'][$param['class']] = [];
                }

                foreach ($param['value'] as $value) {
                    if ($value instanceof Middleware) {
                        static::$container['middleware'][$param['class']] = array_merge(static::$container['middleware'][$param['class']], $value->middleware);
                    } else if ($value instanceof PriorityMiddleware) {
                        static::$container['middleware'][$param['class']][] = $value;
                    }
                }

                break;
        }
    }

    /**
     * @param array $param
     * @return void
     */
    protected function collectMethod(array $param): void
    {
        switch ($param['annotation']) {
            case Mapping::class:
            case RequestMapping::class:
            case GetMapping::class:
            case PostMapping::class:
            case DeleteMapping::class:
            case PatchMapping::class:
            case PutMapping::class:
                static::$container['routes'][$param['class']][] = $param;
                break;
            case Middleware::class:
            case PriorityMiddleware::class:
                if (!isset(static::$container['method_middleware'][$param['class']][$param['method']])) {
                    static::$container['method_middleware'][$param['class']][$param['method']] = [];
                }

                foreach ($param['value'] as $value) {
                    if ($value instanceof Middleware) {
                        static::$container['method_middleware'][$param['class']][$param['method']] = array_merge(
                            static::$container['method_middleware'][$param['class']][$param['method']], $value->middleware
                        );
                    } else if ($value instanceof PriorityMiddleware) {
                        static::$container['method_middleware'][$param['class']][$param['method']][] = $value;
                    }
                }

                break;
        }
    }

    /**
     * @param array $middleware
     * @return array
     */
    protected function buildMiddleware(array $middleware): array
    {
        $wrapValue = function (mixed $value): mixed {
            if (is_array($value)) {
                $value = new PriorityMiddleware($value[0], $value[1] ?? CoreMiddlewareInterface::DEFAULT_PRIORITY);
            }

            return $value;
        };

        return array_map(fn($item) => $wrapValue($item), $middleware);
    }

    /**
     * 构建类路由
     * @param string $class
     * @return array
     * @throws ReflectionException
     */
    protected function buildClassRoutes(string $class): array
    {
        $object = ReflectionManager::reflectClass($class);
        $methods = $object->getMethods(ReflectionMethod::IS_PUBLIC);
        $routes = [];
        foreach ($methods as $method) {
            $methodName = $method->getName();
            $mapping = new RequestMapping('/' . $methodName);
            $routes[] = [
                'class' => $class,
                'method' => $methodName,
                'value' => [
                    [$mapping]
                ]
            ];
        }

        return $routes;
    }
}