<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Support;

use JsonSerializable;
use Larmias\Ai\Agent\Agent;
use Larmias\HttpServer\Handler\SseHandler;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ToolCallChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ToolResultChunk;
use NeuronAI\Chat\Messages\UserMessage;
use Throwable;

use function is_object;
use function is_scalar;
use function is_string;
use function json_encode;
use function method_exists;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * 把 Agent 的流式分片翻译成前端可读的 SSE 事件。
 *
 * 事件约定：
 *   meta  {thread}                    会话标识
 *   delta {text}                      文本分片
 *   tool  {phase,name,input,result}   工具调用开始/结束
 *   done  {}                          本轮结束
 *   error {message}                   出错
 */
final class ChatStream
{
    public static function run(Agent $agent, string $message, SseHandler $handler): void
    {
        self::emit($handler, 'meta', ['thread' => (string) $agent->getThreadId()]);

        try {
            $generator = $agent->stream(new UserMessage($message));

            foreach ($generator as $chunk) {
                if ($chunk instanceof TextChunk) {
                    if ($chunk->content !== '') {
                        self::emit($handler, 'delta', ['text' => $chunk->content]);
                    }

                    continue;
                }

                if ($chunk instanceof ToolCallChunk) {
                    self::emit($handler, 'tool', [
                        'phase' => 'start',
                        'name' => $chunk->tool->getName(),
                        'input' => $chunk->tool->getInputs(),
                    ]);

                    continue;
                }

                if ($chunk instanceof ToolResultChunk) {
                    self::emit($handler, 'tool', [
                        'phase' => 'done',
                        'name' => $chunk->tool->getName(),
                        'result' => self::stringify($chunk->tool->getResult()),
                    ]);
                }
            }

            self::emit($handler, 'done', []);
        } catch (Throwable $e) {
            self::emit($handler, 'error', ['message' => $e->getMessage()]);
        } finally {
            $handler->end();
        }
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

    private static function stringify(mixed $value): string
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

        if ($value instanceof JsonSerializable) {
            return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
