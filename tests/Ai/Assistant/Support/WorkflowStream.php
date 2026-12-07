<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Support;

use Larmias\Ai\Workflow\Workflow;
use Larmias\Event\EventDispatcher;
use Larmias\Event\ListenerProvider;
use Larmias\HttpServer\Handler\SseHandler;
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

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * 把工作流的节点执行翻译成前端可读的 SSE 事件。
 *
 * 事件约定：
 *   meta  {thread,mode}              运行标识
 *   stage {phase,node,key,detail}    节点开始/结束
 *   delta {text}                     最终回答
 *   done  {}                         运行结束
 *   error {message}                  出错
 */
final class WorkflowStream
{
    /**
     * 节点类 => [中文名, 结束后从状态里取的键].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const STAGES = [
        'FetchTimeNode' => ['取当前时间', 'time'],
        'EvaluateNode' => ['计算表达式', 'calculation'],
        'SummarizeNode' => ['汇总回答', 'last_output'],
    ];

    /**
     * @param array<string, mixed> $input
     */
    public static function run(Workflow $workflow, array $input, SseHandler $handler): void
    {
        $provider = new ListenerProvider();
        $workflow->setEventDispatcher(new EventDispatcher($provider));

        $provider->on(WorkflowNodeStart::class, static function (WorkflowNodeStart $event) use ($handler): void {
            self::emit($handler, 'stage', [
                'phase' => 'start',
                'key' => self::key($event->node),
                'node' => self::label($event->node),
                'detail' => '',
            ]);
        });

        $provider->on(WorkflowNodeEnd::class, static function (WorkflowNodeEnd $event) use ($handler): void {
            self::emit($handler, 'stage', [
                'phase' => 'end',
                'key' => self::key($event->node),
                'node' => self::label($event->node),
                'detail' => self::detail($event->node, $event->state),
                'outcome' => $event->outcome->value,
            ]);
        });

        self::emit($handler, 'meta', [
            'thread' => (string) $workflow->getWorkflowId(),
            'mode' => 'workflow',
        ]);

        try {
            $state = $workflow->start($input);

            self::emit($handler, 'delta', [
                'text' => (string) $state->get('last_output', '工作流已执行完成。'),
            ]);

            self::emit($handler, 'done', []);
        } catch (Throwable $e) {
            self::emit($handler, 'error', ['message' => $e->getMessage()]);
        } finally {
            $handler->end();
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

        return is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE);
    }

    private static function shortName(string $node): string
    {
        return str_contains($node, '\\') ? basename(str_replace('\\', '/', $node)) : $node;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function emit(SseHandler $handler, string $event, array $payload): void
    {
        $handler->send([
            'event' => $event,
            'data' => (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }
}
