<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use Generator;
use Larmias\Ai\Agent\Agent;
use NeuronAI\Agent\AgentState;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Providers\ProviderResponse;

class FakeAgent extends Agent
{
    /**
     * @var array<int, mixed>
     */
    public array $received = [];

    public function __construct(protected string $answer = 'answer')
    {
        parent::__construct();
    }

    public function chat(array|Message $messages = [], bool $stream = false): AgentState
    {
        $this->received[] = $messages;

        $state = new AgentState();
        $state->setResponse(new ProviderResponse(new AssistantMessage($this->answer)));

        return $state;
    }

    /**
     * @return Generator<int, TextChunk, mixed, AgentState>
     */
    public function stream(array|Message $messages = []): Generator
    {
        $this->received[] = $messages;

        yield new TextChunk('message-1', 'part-1');
        yield new TextChunk('message-1', 'part-2');

        $state = new AgentState();
        $state->setResponse(new ProviderResponse(new AssistantMessage('part-1part-2')));

        return $state;
    }
}
