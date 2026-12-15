<?php

declare(strict_types=1);

namespace Larmias\HttpServer\Routing;

use Larmias\Routing\Contracts\RouterFactoryInterface;
use Larmias\Routing\Contracts\RouterInterface;
use Larmias\Routing\Rule;
use Larmias\Routing\Dispatched;

/**
 * @method static RouterInterface rule(mixed $method, string $route, mixed $handler)
 * @method static RouterInterface group(mixed $option, ?callable $handler = null)
 * @method static RouterInterface prefix(string $prefix)
 * @method static RouterInterface middleware(mixed $middleware)
 * @method static RouterInterface namespace(string $namespace)
 * @method static Rule[] getRules()
 * @method static Rule|null getRule(string|int $name)
 * @method static Dispatched dispatch(string $method, string $route)
 */
class Router
{
    /**
     * @var string
     */
    protected static string $serverName = 'http';

    /**
     * @var RouterFactoryInterface
     */
    protected static RouterFactoryInterface $routerFactory;

    /**
     * @var RouterInterface[]
     */
    protected static array $routerInstances = [];

    /**
     * @param RouterFactoryInterface $routerFactory
     * @return void
     */
    public static function init(RouterFactoryInterface $routerFactory): void
    {
        static::$routerFactory = $routerFactory;
    }

    /**
     * @param string $serverName
     * @param callable $callback
     * @return void
     */
    public static function addServer(string $serverName, callable $callback): void
    {
        $previous = static::$serverName;
        static::$serverName = $serverName;
        try {
            $callback();
        } finally {
            static::$serverName = $previous;
        }
    }

    /**
     * Adds a GET route to the collection.
     *
     * @param string $route
     * @param mixed $handler
     * @return RouterInterface
     */
    public static function get(string $route, mixed $handler): RouterInterface
    {
        return static::getRouter()->rule('GET', $route, $handler);
    }

    /**
     * Adds a POST route to the collection.
     *
     * @param string $route
     * @param mixed $handler
     * @return RouterInterface
     */
    public static function post(string $route, mixed $handler): RouterInterface
    {
        return static::getRouter()->rule('POST', $route, $handler);
    }

    /**
     * Adds a PUT route to the collection.
     *
     * @param string $route
     * @param mixed $handler
     * @return RouterInterface
     */
    public static function put(string $route, mixed $handler): RouterInterface
    {
        return static::getRouter()->rule('PUT', $route, $handler);
    }

    /**
     * Adds a DELETE route to the collection.
     *
     * @param string $route
     * @param mixed $handler
     * @return RouterInterface
     */
    public static function delete(string $route, mixed $handler): RouterInterface
    {
        return static::getRouter()->rule('DELETE', $route, $handler);
    }

    /**
     * Adds a PATCH route to the collection.
     *
     * @param string $route
     * @param mixed $handler
     * @return RouterInterface
     */
    public static function patch(string $route, mixed $handler): RouterInterface
    {
        return static::getRouter()->rule('PATCH', $route, $handler);
    }

    /**
     * Adds a HEAD route to the collection.
     *
     * @param string $route
     * @param mixed $handler
     * @return RouterInterface
     */
    public static function head(string $route, mixed $handler): RouterInterface
    {
        return static::getRouter()->rule('HEAD', $route, $handler);
    }

    /**
     * @param string|null $serverName
     * @return RouterInterface
     */
    public static function getRouter(?string $serverName = null): RouterInterface
    {
        $serverName = $serverName ?: static::$serverName;
        if (!isset(static::$routerInstances[$serverName])) {
            static::$routerInstances[$serverName] = static::$routerFactory->make();
        }

        return static::$routerInstances[$serverName];
    }

    /**
     * @param string $name
     * @param array $arguments
     * @return mixed
     */
    public static function __callStatic(string $name, array $arguments)
    {
        return static::getRouter()->{$name}(...$arguments);
    }
}
