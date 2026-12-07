<?php

declare(strict_types=1);

namespace Larmias\Ai\Contracts;

use NeuronAI\Providers\AIProviderInterface;

interface ProviderFactoryInterface
{
    /**
     * 依据配置名称创建提供者.
     * @param array<string, mixed> $config 为空时从 ai.providers.{name} 读取
     */
    public function make(string $name, array $config = []): AIProviderInterface;

    /**
     * 解析驱动别名或类名.
     */
    public function resolveDriver(string $driver): string;
}
