<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use Generator;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Chat\Messages\SystemMessage;
use NeuronAI\Chat\Messages\Usage;
use NeuronAI\HttpClient\HttpClientInterface;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Providers\ProviderResponse;

/**
 * 结构化输出测试用提供者：按配置返回固定文本，不做任何网络请求。
 */
final class StructuredProvider implements AIProviderInterface
{
    public function __construct(
        private string $model = 'fake',
        private string $payload = '{}',
    ) {
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function systemPrompt(string|SystemMessage|null $prompt): AIProviderInterface
    {
        return $this;
    }

    public function setTools(array $tools): AIProviderInterface
    {
        return $this;
    }

    public function setHttpClient(HttpClientInterface $client): AIProviderInterface
    {
        return $this;
    }

    public function chat(Message ...$messages): ProviderResponse
    {
        return new ProviderResponse($this->message());
    }

    public function stream(Message ...$messages): Generator
    {
        yield new TextChunk('fake-message', $this->payload);

        return new ProviderResponse($this->message());
    }

    public function structured(array|Message $messages, string $class, array $response_schema): ProviderResponse
    {
        return new ProviderResponse($this->message());
    }

    /**
     * 固定用量，便于断言事件里的 token 统计.
     */
    private function message(): AssistantMessage
    {
        return (new AssistantMessage($this->payload))->setUsage(new Usage(7, 3, 1, 0));
    }
}
