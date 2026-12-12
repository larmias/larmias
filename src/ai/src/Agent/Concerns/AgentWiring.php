<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Concerns;

use Larmias\Ai\Agent\Memory\ThreadIndexInterface;
use Larmias\Ai\Agent\Tools\ToolResolver;
use Larmias\Ai\Contracts\AiManagerInterface;
use Larmias\Context\ApplicationContext;
use Larmias\Contracts\ContainerInterface;
use NeuronAI\Providers\AIProviderInterface;

/**
 * 框架侧 Agent 的装配粘合：提供者、工具解析与容器访问。
 *
 * Agent 与 RagAgent 都继承自 neuron 的不同基类，靠这个 trait 复用同一套装配逻辑。
 */
trait AgentWiring
{
    /**
     * 提供者配置名，为空时使用 ai.default.
     */
    protected ?string $providerName = null;

    protected ?ToolResolver $toolResolver = null;

    protected ?ThreadIndexInterface $threadIndex = null;

    public function setProviderName(?string $name): static
    {
        $this->providerName = $name;

        return $this;
    }

    public function setToolResolver(ToolResolver $resolver): static
    {
        $this->toolResolver = $resolver;

        return $this;
    }

    public function setThreadIndex(ThreadIndexInterface $index): static
    {
        $this->threadIndex = $index;

        return $this;
    }

    /**
     * tools() 可以直接返回工具类名，由容器解析出实例.
     * @return array<array-key, mixed>
     */
    public function getTools(): array
    {
        return $this->toolResolver()->resolve(parent::getTools());
    }

    /**
     * 未显式注入提供者时的兜底解析.
     */
    protected function provider(): AIProviderInterface
    {
        return $this->container()->get(AiManagerInterface::class)->provider($this->providerName);
    }

    protected function toolResolver(): ToolResolver
    {
        return $this->toolResolver ??= $this->container()->get(ToolResolver::class);
    }

    protected function container(): ContainerInterface
    {
        return ApplicationContext::getContainer();
    }
}
