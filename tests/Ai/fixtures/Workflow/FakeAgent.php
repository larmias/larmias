<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use Larmias\Ai\Agent\Agent;
use NeuronAI\Agent\AgentState;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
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
}
