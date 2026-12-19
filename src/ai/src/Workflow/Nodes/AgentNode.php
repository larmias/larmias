<?php

declare(strict_types=1);

namespace Larmias\Ai\Workflow\Nodes;

use Generator;
use Larmias\Ai\Agent\Contracts\AgentInterface;
use Larmias\Ai\Agent\Contracts\AgentManagerInterface;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Workflow\Contracts\WorkflowInput;
use Larmias\Context\ApplicationContext;
use NeuronAI\Agent\AgentState;
use NeuronAI\Chat\Messages\ContentBlocks\TextContent;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Workflow\Events\Event;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;
use ReflectionClass;

use function get_object_vars;
use function is_string;
use function json_encode;
use function sprintf;
use function str_ends_with;
use function strtolower;
use function substr;

use const JSON_UNESCAPED_UNICODE;

/**
 * 在一个节点里执行已装配的 Agent。
 *
 * 子类只需给 __invoke 声明事件类型：
 *
 *   public function __invoke(StartEvent $event, WorkflowState $state): Researched
 *   {
 *       return new Researched($this->runAgent($event, $state));
 *   }
 */
abstract class AgentNode extends Node
{
    /**
     * 输出写入 WorkflowState 的键，默认为节点类名去掉 Node 后的小写形式.
     */
    protected ?string $outputKey = null;

    /**
     * @param string $agent 配置别名或 Agent 类名
     * @param null|string $instruction 追加到系统提示词之后的本阶段说明
     * @param null|string $thread 会话标识后缀，默认为节点类名
     */
    public function __construct(
        protected string $agent,
        protected ?string $instruction = null,
        protected ?string $thread = null,
    ) {
    }

    /**
     * 执行 Agent 并把结果记入状态
     */
    protected function runAgent(Event $event, WorkflowState $state): string
    {
        $agent = $this->agents()->make($this->agent, $this->threadId($state));

        $this->applyInstruction($agent);

        $result = $agent->chat(new UserMessage($this->prompt($event, $state)));

        if ($result->isInterrupted()) {
            throw new AiException(sprintf(
                'Agent [%s] is waiting for approval inside workflow node [%s]. '
                . 'Approve or reject it first, then resume the workflow.',
                $this->agent,
                $this->key()
            ));
        }

        $output = (string) ($result->getMessage()?->getContent() ?? '');

        $this->recordOutput($output, $state);

        return $output;
    }

    /**
     * 流式执行 Agent，把分片交给上层，生成器返回最终文本.
     *
     * 子类用法：
     *
     *   public function __invoke(StartEvent $event, WorkflowState $state): Generator
     *   {
     *       $output = yield from $this->streamAgent($event, $state);
     *
     *       return new Researched($output);
     *   }
     *
     * @return Generator<int, object|string, mixed, string>
     */
    protected function streamAgent(Event $event, WorkflowState $state): Generator
    {
        $agent = $this->agents()->make($this->agent, $this->threadId($state));

        $this->applyInstruction($agent);

        $stream = $agent->stream(new UserMessage($this->prompt($event, $state)));
        $output = '';

        foreach ($stream as $chunk) {
            if ($chunk instanceof TextChunk) {
                $output .= $chunk->content;
            }

            yield $chunk;
        }

        $result = $stream->getReturn();

        if (! $result instanceof AgentState) {
            throw new AiException(sprintf('Agent [%s] did not return a state inside workflow node [%s].', $this->agent, $this->key()));
        }

        if ($result->isInterrupted()) {
            throw new AiException(sprintf(
                'Agent [%s] is waiting for approval inside workflow node [%s]. '
                . 'Approve or reject it first, then resume the workflow.',
                $this->agent,
                $this->key()
            ));
        }

        if ($output === '') {
            $output = (string) ($result->getMessage()?->getContent() ?? '');
        }

        $this->recordOutput($output, $state);

        return $output;
    }

    /**
     * 把本阶段说明追加到系统提示词之后.
     *
     * neuron 的 getInstructions() 在 Agent 未固化提示词时每次返回新实例，修改后必须写回才会生效.
     */
    protected function applyInstruction(AgentInterface $agent): void
    {
        if ($this->instruction === null || $this->instruction === '') {
            return;
        }

        $instructions = $agent->getInstructions();
        $instructions->addContent(new TextContent($this->instruction));
        $agent->setInstructions($instructions);
    }

    /**
     * 把本节点的结果写入工作流状态.
     */
    protected function recordOutput(string $output, WorkflowState $state): void
    {
        $outputs = (array) $state->get('agent_outputs', []);
        $outputs[$this->key()] = $output;

        $state->set('agent_outputs', $outputs);
        $state->set('last_output', $output);
    }

    /**
     * 上游事件转换为本次提问.
     */
    protected function prompt(Event $event, WorkflowState $state): string
    {
        if ($event instanceof WorkflowInput) {
            return $event->input($state);
        }

        $vars = get_object_vars($event);

        if ($vars !== []) {
            return (string) json_encode($vars, JSON_UNESCAPED_UNICODE);
        }

        $input = $state->get('input', '');

        return is_string($input) ? $input : (string) json_encode($input, JSON_UNESCAPED_UNICODE);
    }

    /**
     * 会话标识：工作流运行标识 + 节点键，保证同一节点多次执行能续上历史.
     */
    protected function threadId(WorkflowState $state): string
    {
        $workflowId = $state->getWorkflowId() ?? (string) $state->get('__workflow_id', 'workflow');

        return $workflowId . ':' . ($this->thread ?? $this->key());
    }

    protected function key(): string
    {
        if ($this->outputKey !== null) {
            return $this->outputKey;
        }

        $short = (new ReflectionClass($this))->getShortName();

        return strtolower(str_ends_with($short, 'Node') ? substr($short, 0, -4) : $short);
    }

    protected function agents(): AgentManagerInterface
    {
        return ApplicationContext::getContainer()->get(AgentManagerInterface::class);
    }
}
