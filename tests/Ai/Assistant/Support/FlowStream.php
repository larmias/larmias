<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Support;

use Closure;
use Larmias\Ai\Workflow\Workflow;
use Larmias\Event\EventDispatcher;
use Larmias\Event\ListenerProvider;
use Larmias\HttpServer\Handler\SseHandler;
use NeuronAI\Agent\Interrupt\ApprovalRequest;
use NeuronAI\Workflow\Observability\WorkflowNodeEnd;
use NeuronAI\Workflow\Observability\WorkflowNodeStart;
use NeuronAI\Workflow\WorkflowState;
use Throwable;

use function basename;
use function is_string;
use function json_encode;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function strtolower;
use function substr;
use function time;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * 把带人工卡点的流程（报价 / 收货确认）翻译成前端可读的 SSE 事件。
 *
 * 事件约定：
 *   meta    {thread,mode,flow}                     运行标识
 *   stage   {phase,node,key,detail,outcome}        节点开始/结束
 *   message {text}                                 机器人展示的正文（报价、收货通知、最终结果）
 *   pending {flow,run_id,message,actions}          等待用户在页面上点击确认按钮
 *   done    {}                                     本轮结束
 *   error   {message}                              出错
 */
final class FlowStream
{
    /**
     * 节点类 => [中文名, 结束后从状态里取的键].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const STAGES = [
        'QuotePricingNode' => ['计算报价', 'quote_no'],
        'QuoteConfirmNode' => ['等待确认', 'decision'],
        'QuoteFailedNode' => ['整理提示', 'failed_reason'],
        'DeliveryNoticeNode' => ['整理收货通知', 'order_no'],
        'DeliveryConfirmNode' => ['等待确认', 'delivery_decision'],
    ];

    /**
     * @param null|Closure(string):void $recorder 把机器人展示的文本写入会话历史
     */
    public function __construct(
        protected SseHandler $handler,
        protected PendingStore $pending,
        protected ?Closure $recorder = null,
    ) {
    }

    /**
     * @param array<string, mixed> $input
     */
    public function run(Workflow $workflow, string $thread, string $flow, array $input): void
    {
        $this->listen($workflow);
        $this->emit('meta', ['thread' => $thread, 'mode' => 'flow', 'flow' => $flow]);

        try {
            $state = $workflow->start($input);
            $this->finish($workflow, $thread, $flow, $state);
        } catch (Throwable $e) {
            $this->emit('error', ['message' => $e->getMessage()]);
        } finally {
            $this->handler->end();
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function resume(Workflow $workflow, string $thread, string $flow, array $payload): void
    {
        $this->listen($workflow);
        $this->emit('meta', ['thread' => $thread, 'mode' => 'flow', 'flow' => $flow]);

        try {
            $state = $workflow->resume($payload);
            $this->finish($workflow, $thread, $flow, $state);
        } catch (Throwable $e) {
            $this->emit('error', ['message' => $e->getMessage()]);
        } finally {
            $this->handler->end();
        }
    }

    private function finish(Workflow $workflow, string $thread, string $flow, WorkflowState $state): void
    {
        $runId = (string) $workflow->getWorkflowId();

        if ($state->isInterrupted()) {
            $text = (string) $state->get('pending_text', '');
            $request = $workflow->pending();
            $message = '';
            $actions = [];
            $expiresAt = null;

            if ($request instanceof ApprovalRequest) {
                $message = $request->getMessage();

                foreach ($request->getActions() as $action) {
                    $actions[] = [
                        'id' => $action->id,
                        'name' => $action->name,
                        'description' => (string) ($action->description ?? ''),
                    ];
                }

                $expiresAt = $request->getExpiresAt()?->getTimestamp();
            }

            if ($text !== '') {
                $this->message($text);
            }

            $this->pending->put($thread, [
                'flow' => $flow,
                'workflow' => (string) ($workflow->getDefinitionName() ?? ''),
                'run_id' => $runId,
                'text' => $text,
                'message' => $message,
                'actions' => $actions,
                'expires_at' => $expiresAt,
                'created_at' => time(),
            ]);

            $this->emit('pending', [
                'flow' => $flow,
                'run_id' => $runId,
                'message' => $message,
                'actions' => $actions,
            ]);

            $this->emit('done', []);

            return;
        }

        $text = (string) $state->get('last_output', '');

        if ($text !== '') {
            $this->message($text);
        }

        $this->pending->forget($thread);
        $this->emit('done', []);
    }

    private function listen(Workflow $workflow): void
    {
        $provider = new ListenerProvider();
        $workflow->setEventDispatcher(new EventDispatcher($provider));

        $provider->on(WorkflowNodeStart::class, function (WorkflowNodeStart $event): void {
            $this->emit('stage', [
                'phase' => 'start',
                'key' => self::key($event->node),
                'node' => self::label($event->node),
                'detail' => '',
            ]);
        });

        $provider->on(WorkflowNodeEnd::class, function (WorkflowNodeEnd $event): void {
            $this->emit('stage', [
                'phase' => 'end',
                'key' => self::key($event->node),
                'node' => self::label($event->node),
                'detail' => self::detail($event->node, $event->state),
                'outcome' => $event->outcome->value,
            ]);
        });
    }

    private function message(string $text): void
    {
        $this->emit('message', ['text' => $text]);

        if ($this->recorder !== null) {
            ($this->recorder)($text);
        }
    }

    private static function label(string $node): string
    {
        $short = self::shortName($node);

        return self::STAGES[$short][0] ?? $short;
    }

    private static function key(string $node): string
    {
        $short = self::shortName($node);

        return strtolower(str_ends_with($short, 'Node') ? substr($short, 0, -4) : $short);
    }

    private static function detail(string $node, WorkflowState $state): string
    {
        $key = self::STAGES[self::shortName($node)][1] ?? 'last_output';
        $value = $state->get($key, '');

        if (is_string($value)) {
            return $value;
        }

        return $value === null ? '' : (string) json_encode($value, JSON_UNESCAPED_UNICODE);
    }

    private static function shortName(string $node): string
    {
        return str_contains($node, '\\') ? basename(str_replace('\\', '/', $node)) : $node;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function emit(string $event, array $payload): void
    {
        $this->handler->send([
            'event' => $event,
            'data' => (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }
}