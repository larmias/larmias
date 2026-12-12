<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use Generator;
use Larmias\Ai\Agent\Agent;
use Larmias\Ai\Agent\Contracts\AgentManagerInterface;
use NeuronAI\Agent\AgentState;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Workflow\WorkflowRunSnapshot;

class FakeAgentManager implements AgentManagerInterface
{
    /**
     * @var array<int, array{name: string, thread: null|string, agent: FakeAgent}>
     */
    public array $made = [];

    public function make(string $name, ?string $threadId = null): Agent
    {
        $agent = new FakeAgent('from-' . $name);
        $this->made[] = ['name' => $name, 'thread' => $threadId, 'agent' => $agent];

        return $agent;
    }

    public function chat(string $name, array|Message|string $messages, ?string $threadId = null): ?Message
    {
        return null;
    }

    public function stream(string $name, array|Message|string $messages, ?string $threadId = null): Generator
    {
        yield from [];
    }

    public function history(string $name, string $threadId, ?int $limit = null, ?string $before = null): array
    {
        return [];
    }

    public function clear(string $name, string $threadId): void
    {
    }

    public function threads(string $name, ?int $limit = null): array
    {
        return [];
    }

    public function forgetThread(string $name, string $threadId): void
    {
    }

    public function usage(string $name, string $threadId): array
    {
        return ['input' => 0, 'output' => 0, 'cached' => 0, 'reasoning' => 0, 'total' => 0, 'messages' => 0];
    }

    public function structured(
        string $name,
        array|Message|string $messages,
        ?string $class = null,
        int $maxRetries = 1,
        ?string $threadId = null,
    ): mixed {
        return null;
    }

    public function status(string $name, string $threadId): ?WorkflowRunSnapshot
    {
        return null;
    }

    public function abandon(string $name, string $threadId): bool
    {
        return false;
    }

    public function pendingToolResults(string $name, string $threadId): array
    {
        return [];
    }

    public function submitToolResults(string $name, string $threadId, array $results): AgentState
    {
        return new AgentState();
    }

    public function submitToolResultsStream(string $name, string $threadId, array $results): Generator
    {
        yield from [];
    }

    public function pending(string $name, string $threadId): array
    {
        return [];
    }

    public function decide(string $name, string $threadId, array $decisions): AgentState
    {
        return new AgentState();
    }

    public function decideStream(string $name, string $threadId, array $decisions): Generator
    {
        yield from [];
    }

    public function approve(string $name, string $threadId): AgentState
    {
        return new AgentState();
    }

    public function reject(string $name, string $threadId, ?string $reason = null): AgentState
    {
        return new AgentState();
    }
}
