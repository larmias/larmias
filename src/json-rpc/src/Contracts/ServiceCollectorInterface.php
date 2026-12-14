<?php

declare(strict_types=1);

namespace Larmias\JsonRpc\Contracts;

interface ServiceCollectorInterface
{
    /**
     * 注册服务
     * @param array<int, array{0: string, 1: string}|string>|string $services
     */
    public function register(array|string $services): ServiceCollectorInterface;

    /**
     * 注册服务类.
     * @param array<int, string>|string $services
     */
    public function registerService(array|string $services): ServiceCollectorInterface;

    /**
     * 服务调度.
     */
    public function dispatch(RequestInterface $request): ResponseInterface;
}
