<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Events;

use NeuronAI\Chat\Messages\Message;

/**
 * 一次 Agent 运行结束。
 *
 * 由框架侧 Agent 在 chat/stream/structured 结束时派发，审批恢复路径由 AgentManager 补发。
 */
final class AgentRunFinished
{
    /**
     * @param array{input: int, output: int, cached: int, reasoning: int, total: int, messages: int} $usage
     */
    public function __construct(
        public readonly string $agent,
        public readonly ?string $threadId,
        public readonly ?Message $message,
        public readonly array $usage,
        public readonly float $duration,
        public readonly bool $interrupted,
        public readonly int $steps,
    ) {
    }
}
