<?php

declare(strict_types=1);

namespace Larmias\Config;

use Larmias\Context\ApplicationContext;
use Larmias\Contracts\ConfigInterface;
use RuntimeException;
use Throwable;

/**
 * 配置操作辅助函数
 * @param mixed $key
 * @param mixed $value
 * @return mixed
 * @throws Throwable
 */
function config(mixed $key = null, mixed $value = null): mixed
{
    if (!ApplicationContext::hasContainer()) {
        throw new RuntimeException('The application context lacks the container.');
    }

    $container = ApplicationContext::getContainer();

    if (!$container->has(ConfigInterface::class)) {
        throw new RuntimeException('ConfigInterface is missing in container.');
    }

    /** @var ConfigInterface $config */
    $config = $container->get(ConfigInterface::class);
    if ($key === null && $value === null) {
        return $config;
    }

    if (is_array($key)) {
        return $config->set($key);
    }
    return str_starts_with($key, '?') ? $config->has($key) : $config->get($key, $value);
}