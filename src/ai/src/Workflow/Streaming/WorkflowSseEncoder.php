<?php

declare(strict_types=1);

namespace Larmias\Ai\Workflow\Streaming;

use Generator;
use Larmias\Ai\Agent\Streaming\StreamTranslator;
use NeuronAI\Workflow\Events\InterruptEvent;
use NeuronAI\Workflow\Streaming\ProtocolEvent;
use NeuronAI\Workflow\WorkflowState;
use Throwable;

use function is_object;
use function is_string;
use function json_encode;
use function sprintf;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * 把工作流的原始事件流编码成 SSE 帧。
 *
 * 支持三类输入：协议事件、中断事件、Agent 流式分片；其余对象会被忽略，
 * 需要完整原始事件时请直接使用 Workflow::stream()。
 */
final class WorkflowSseEncoder
{
    /**
     * @param Generator<int, object|string, mixed, WorkflowState> $events
     * @return Generator<int, string, mixed, ?WorkflowState>
     */
    public static function encode(Generator $events): Generator
    {
        try {
            while ($events->valid()) {
                $frame = self::frame($events->current());

                if ($frame !== null) {
                    yield $frame;
                }

                $events->next();
            }
        } catch (Throwable $e) {
            yield self::event('error', ['message' => $e->getMessage()]);

            return null;
        }

        $state = $events->getReturn();

        yield self::event('done', [
            'workflow_id' => $state->getWorkflowId(),
            'run_id' => $state->getRunId(),
            'status' => $state->getStatus()->value,
        ]);

        return $state;
    }

    /**
     * 把一个原始事件转换成 SSE 帧，无法识别时返回 null.
     */
    private static function frame(mixed $item): ?string
    {
        if (is_string($item)) {
            return self::event('delta', ['text' => $item]);
        }

        if (! is_object($item)) {
            return null;
        }

        if ($item instanceof ProtocolEvent) {
            return self::event($item->type, $item->data);
        }

        if ($item instanceof InterruptEvent) {
            return self::event('interrupt', $item->request->jsonSerialize());
        }

        $translated = StreamTranslator::translate($item);

        if ($translated === null) {
            return null;
        }

        return self::event($translated['event'], $translated['data']);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function event(string $event, array $data): string
    {
        return sprintf(
            "event: %s\ndata: %s\n\n",
            $event,
            json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }
}
