<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\RAG;

use Larmias\Ai\Agent\Concerns\AgentLifecycle;
use Larmias\Ai\Agent\Concerns\AgentWiring;
use Larmias\Ai\Agent\Contracts\AgentInterface;
use NeuronAI\RAG\RAG as NeuronRag;

/**
 * 框架侧 RAG 基类。
 *
 * neuron 的 RAG 是 Agent 的兄弟实现（都继承同一个 Agent 基类），因此单独提供基类，
 * 装配逻辑与 Agent 共用 AgentWiring，向量库与嵌入由 AgentManager 按配置注入。
 */
abstract class RagAgent extends NeuronRag implements AgentInterface
{
    use AgentLifecycle;
    use AgentWiring;
}
