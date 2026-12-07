<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Tools;

use Larmias\Context\ApplicationContext;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use NeuronAI\Tools\Tool as NeuronTool;

/**
 * 带框架能力的工具基类：可直接从容器取服务与配置。
 */
abstract class Tool extends NeuronTool
{
    protected function container(): ContainerInterface
    {
        return ApplicationContext::getContainer();
    }

    protected function config(?string $key = null, mixed $default = null): mixed
    {
        /** @var ConfigInterface $config */
        $config = $this->container()->get(ConfigInterface::class);

        return $config->get($key, $default);
    }
}
