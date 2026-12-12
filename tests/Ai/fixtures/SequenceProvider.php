<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use Generator;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Chat\Messages\SystemMessage;
use NeuronAI\HttpClient\HttpClientInterface;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Providers\HandleWithTools;
use NeuronAI\Providers\ProviderResponse;

use function array_shift;

/**
 * 按队列返回预设响应的测试提供者，用于工具调用与外部结果回填链路.
 */
final class SequenceProvider implements AIProviderInterface
{
    use HandleWithTools;

    /**
     * @var array<int, Message>
     */
    public static array $responses = [];

    public function __construct(private string $model = 'sequence')
    {
    }

    public static function reset(Message ...$responses): void
    {
        self::$responses = $responses;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function systemPrompt(string|SystemMessage|null $prompt): AIProviderInterface
    {
        return $this;
    }

    public function setHttpClient(HttpClientInterface $client): AIProviderInterface
    {
        return $this;
    }

    public function chat(Message ...$messages): ProviderResponse
    {
        return new ProviderResponse(array_shift(self::$responses) ?? new AssistantMessage('done'));
    }

    public function stream(Message ...$messages): Generator
    {
        yield new TextChunk('sequence', 'chunk');

        return $this->chat(...$messages);
    }

    public function structured(array|Message $messages, string $class, array $response_schema): ProviderResponse
    {
        return $this->chat();
    }
}
