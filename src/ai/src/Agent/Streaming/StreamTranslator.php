<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Streaming;

use NeuronAI\Chat\Messages\Stream\Chunks\AudioChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ImageChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ReasoningChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ToolArgumentChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ToolCallChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ToolResultChunk;

use function is_object;
use function is_scalar;
use function is_string;
use function json_encode;
use function method_exists;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * 把 neuron 的流式分片翻译成前端可读的事件。
 *
 * 只负责分片到事件的映射；meta / done / error 依赖线程与异常上下文，由调用方发送。
 */
final class StreamTranslator
{
    /**
     * @return null|array{event: string, data: array<string, mixed>}
     */
    public static function translate(object $chunk): ?array
    {
        if ($chunk instanceof TextChunk) {
            return ['event' => 'delta', 'data' => ['text' => $chunk->content]];
        }

        if ($chunk instanceof ReasoningChunk) {
            return ['event' => 'reasoning', 'data' => ['text' => $chunk->content]];
        }

        if ($chunk instanceof ToolCallChunk) {
            return ['event' => 'tool', 'data' => [
                'phase' => 'start',
                'name' => $chunk->tool->getName(),
                'input' => $chunk->tool->getInputs(),
            ]];
        }

        if ($chunk instanceof ToolArgumentChunk) {
            return ['event' => 'tool', 'data' => [
                'phase' => 'args',
                'name' => $chunk->toolName,
                'delta' => $chunk->delta,
                'call_id' => $chunk->toolCallId,
            ]];
        }

        if ($chunk instanceof ToolResultChunk) {
            return ['event' => 'tool', 'data' => [
                'phase' => 'done',
                'name' => $chunk->tool->getName(),
                // 没有结果时 getResult() 会抛异常
                'result' => $chunk->tool->hasResult() ? self::stringify($chunk->tool->getResult()) : null,
            ]];
        }

        if ($chunk instanceof ImageChunk) {
            return ['event' => 'image', 'data' => ['content' => $chunk->content]];
        }

        if ($chunk instanceof AudioChunk) {
            return ['event' => 'audio', 'data' => ['content' => $chunk->content]];
        }

        return null;
    }

    /**
     * 工具结果统一成字符串，复杂结构转 JSON.
     */
    public static function stringify(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        if (is_object($value) && method_exists($value, '__toString')) {
            return (string) $value;
        }

        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
