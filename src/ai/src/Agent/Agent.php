<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent;

use Larmias\Ai\Agent\Concerns\AgentLifecycle;
use Larmias\Ai\Agent\Concerns\AgentWiring;
use Larmias\Ai\Agent\Contracts\AgentInterface;
use NeuronAI\Agent\Agent as NeuronAgent;

/**
 * 框架侧 Agent 基类。
 *
 * 提供者、会话存储与工具都由 AgentManager 装配，子类只需声明提示词与工具。
 */
abstract class Agent extends NeuronAgent implements AgentInterface
{
    use AgentLifecycle;
    use AgentWiring;
}
