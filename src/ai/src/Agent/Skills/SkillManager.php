<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Skills;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Support\AgentAlias;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use NeuronAI\Tools\Toolkits\ToolkitInterface;

use function array_filter;
use function array_unique;
use function array_values;
use function class_exists;
use function in_array;
use function is_array;
use function is_string;
use function sprintf;

/**
 * 技能装配器：把配置声明的工具包挂到 Agent 上。
 *
 * 技能即 neuron 的 Toolkit——一组工具加一段指南文本，指南由 neuron 在每次执行时追加到系统提示词。
 * 声明支持双向：Agent 侧写 skills 列表，或技能侧写 agents 列表（含 "*" 表示全部）。
 */
class SkillManager
{
    public function __construct(protected ContainerInterface $container, protected ConfigInterface $config)
    {
    }

    /**
     * 解析某个 Agent 需要挂载的技能.
     * @return array<ToolkitInterface>
     */
    public function resolve(string $agent): array
    {
        $toolkits = [];

        foreach ($this->names($agent) as $name) {
            $toolkits[] = $this->make($name);
        }

        return $toolkits;
    }

    /**
     * 该 Agent 声明的技能名，按声明顺序去重.
     * @return array<int, string>
     */
    public function names(string $agent): array
    {
        $agent = AgentAlias::resolve($this->config, $agent);
        $names = [];

        foreach ((array) $this->config->get('ai.agents.' . $agent . '.skills', []) as $skill) {
            if (is_string($skill) && $skill !== '') {
                $names[] = $skill;
            }
        }

        foreach ((array) $this->config->get('ai.skills', []) as $skill => $settings) {
            $agents = is_array($settings) ? (array) ($settings['agents'] ?? []) : [];

            if (in_array($agent, $agents, true) || in_array('*', $agents, true)) {
                $names[] = (string) $skill;
            }
        }

        return array_values(array_unique(array_filter($names, static fn (string $name): bool => $name !== '')));
    }

    /**
     * 按名称构建技能实例，每次都是新实例.
     */
    public function make(string $name): ToolkitInterface
    {
        $settings = (array) $this->config->get('ai.skills.' . $name, []);

        if ($settings === []) {
            throw new AiException(sprintf('AI skill [%s] is not configured.', $name));
        }

        $class = (string) ($settings['toolkit'] ?? $settings['class'] ?? $name);

        if (! class_exists($class)) {
            throw new AiException(sprintf('AI skill [%s] points to a missing toolkit class [%s].', $name, $class));
        }

        $toolkit = $this->container->make($class, [], true);

        if (! $toolkit instanceof ToolkitInterface) {
            throw new AiException(sprintf(
                'AI skill [%s] must implement %s, got %s.',
                $name,
                ToolkitInterface::class,
                $class
            ));
        }

        return $toolkit;
    }
}
