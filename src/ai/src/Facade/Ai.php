<?php

declare(strict_types=1);

namespace Larmias\Ai\Facade;

use Generator;
use Larmias\Ai\Agent\Contracts\AgentManagerInterface;
use Larmias\Ai\Agent\Contracts\LarmiasAgentInterface;
use Larmias\Ai\Contracts\AiManagerInterface;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Workflow\Contracts\WorkflowManagerInterface;
use Larmias\Ai\Workflow\Workflow;
use Larmias\Facade\AbstractFacade;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Interrupt\Action;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Providers\AIProviderInterface;
use Throwable;

/**
 * @method static AIProviderInterface provider(?string $name = null)
 * @method static Message chat(Message|array|string $messages, ?string $name = null)
 * @method static Generator stream(Message|array|string $messages, ?string $name = null)
 * @method static mixed getConfig(?string $key = null, mixed $default = null)
 */
class Ai extends AbstractFacade
{
    public static function getFacadeAccessor(): object|string
    {
        return AiManagerInterface::class;
    }

    /**
     * 装配一个 Agent，$agent 可以是配置别名或 Agent 类名.
     */
    public static function agent(string $agent, ?string $threadId = null): LarmiasAgentInterface
    {
        return static::agentManager()->make($agent, $threadId);
    }

    /**
     * 装配一个工作流，$workflow 可以是配置别名或工作流类名.
     */
    public static function workflow(string $workflow, ?string $runId = null): Workflow
    {
        return static::workflowManager()->make($workflow, $runId);
    }

    /**
     * 待审批动作.
     * @return array<Action>
     */
    public static function pending(string $agent, string $threadId): array
    {
        return static::agentManager()->pending($agent, $threadId);
    }

    /**
     * 提交审批决定.
     * @param array<string, mixed> $decisions
     */
    public static function decide(string $agent, string $threadId, array $decisions): AgentState
    {
        return static::agentManager()->decide($agent, $threadId, $decisions);
    }

    /**
     * 通过全部待审动作.
     */
    public static function approve(string $agent, string $threadId): AgentState
    {
        return static::agentManager()->approve($agent, $threadId);
    }

    /**
     * 驳回全部待审动作.
     */
    public static function reject(string $agent, string $threadId, ?string $reason = null): AgentState
    {
        return static::agentManager()->reject($agent, $threadId, $reason);
    }

    protected static function agentManager(): AgentManagerInterface
    {
        $container = static::getContainer();

        if ($container === null) {
            throw new AiException('The container is not available, start the application first.');
        }

        /** @var AgentManagerInterface $manager */
        $manager = $container->get(AgentManagerInterface::class);

        return $manager;
    }

    /**
     * @throws Throwable
     */
    protected static function workflowManager(): WorkflowManagerInterface
    {
        $container = static::getContainer();

        if ($container === null) {
            throw new AiException('The container is not available, start the application first.');
        }

        /** @var WorkflowManagerInterface $manager */
        $manager = $container->get(WorkflowManagerInterface::class);

        return $manager;
    }
}
