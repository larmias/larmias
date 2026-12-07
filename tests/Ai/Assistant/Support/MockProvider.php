<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Support;

use Generator;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Chat\Messages\SystemMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Exceptions\ProviderException;
use NeuronAI\HttpClient\HttpClientInterface;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Providers\ProviderResponse;
use NeuronAI\Tools\ToolCall;

use function count;
use function json_encode;
use function mb_str_split;
use function preg_match;
use function preg_match_all;
use function trim;
use function usleep;

use const JSON_UNESCAPED_UNICODE;

/**
 * 离线演示用的本地模型：不依赖网络与 API Key，完整跑通「流式 + 工具调用」链路。
 *
 * 它只做两件事：把用户消息流式回显；识别到时间/算术意图时发起对应的工具调用。
 * 接入真实模型时把 AI_MOCK 设为 0 即可，Agent 与前端代码完全不用改。
 */
final class MockProvider implements AIProviderInterface
{
    /**
     * @var array<int, mixed>
     */
    protected array $tools = [];

    protected ?string $system = null;

    public function __construct(protected string $model = DemoConfig::MOCK_MODEL)
    {
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function systemPrompt(SystemMessage|string|null $prompt): AIProviderInterface
    {
        $this->system = $prompt instanceof SystemMessage ? $prompt->getContent() : $prompt;

        return $this;
    }

    public function setTools(array $tools): AIProviderInterface
    {
        $this->tools = $tools;

        return $this;
    }

    public function setHttpClient(HttpClientInterface $client): AIProviderInterface
    {
        return $this;
    }

    public function chat(Message ...$messages): ProviderResponse
    {
        return new ProviderResponse($this->reply($messages));
    }

    public function stream(Message ...$messages): Generator
    {
        $reply = $this->reply($messages);

        // 工具调用轮不需要文本分片，Agent 会据此执行工具
        if ($reply instanceof ToolCallMessage) {
            return new ProviderResponse($reply);
        }

        $id = (string) ($reply->getId() ?: 'mock-message');
        $text = (string) $reply->getContent();

        foreach (mb_str_split($text, 3) as $piece) {
            usleep(30_000);
            yield new TextChunk($id, $piece);
        }

        return new ProviderResponse($reply);
    }

    public function structured(array|Message $messages, string $class, array $response_schema): ProviderResponse
    {
        throw new ProviderException('MockProvider 不支持结构化输出。');
    }

    /**
     * @param array<Message> $messages
     */
    protected function reply(array $messages): Message
    {
        [$index, $text] = $this->lastUserMessage($messages);
        $toolResult = $index >= 0 ? $this->toolResultAfter($messages, $index) : null;

        if ($toolResult === null) {
            $intent = self::intent($text);

            if ($intent !== null) {
                return new ToolCallMessage(null, [
                    ToolCall::make($intent['name'], 'call_mock_' . $intent['name'], $intent['arguments']),
                ]);
            }
        }

        return new AssistantMessage(self::replyText($text, $toolResult));
    }

    /**
     * @param array<Message> $messages
     * @return array{0: int, 1: string}
     */
    protected function lastUserMessage(array $messages): array
    {
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            $message = $messages[$i];

            if ($message instanceof UserMessage && ! $message instanceof ToolResultMessage) {
                return [$i, (string) $message->getContent()];
            }
        }

        return [-1, ''];
    }

    /**
     * @param array<Message> $messages
     */
    protected function toolResultAfter(array $messages, int $index): ?string
    {
        for ($i = $index + 1, $count = count($messages); $i < $count; $i++) {
            $message = $messages[$i];

            if (! $message instanceof ToolResultMessage) {
                continue;
            }

            $results = [];

            foreach ($message->getToolCalls() as $call) {
                $result = $call->getResult();

                if ($result === null) {
                    continue;
                }

                $results[] = trim(
                    is_object($result) && method_exists($result, '__toString') ? (string) $result : (string) $result,
                    "\" \n\r\t"
                );
            }

            if ($results !== []) {
                return implode("\n", $results);
            }
        }

        return null;
    }

    /**
     * @return array{name: string, arguments: array<string, string>}|null
     */
    protected static function intent(string $text): ?array
    {
        if (preg_match('/[0-9]/', $text) === 1 && preg_match_all('/[0-9+\-*\/.()\s]{3,}/', $text, $matches) > 0) {
            foreach ($matches[0] as $candidate) {
                $candidate = trim($candidate);

                if ($candidate !== '' && preg_match('/[+\-*\/]/', $candidate) === 1) {
                    return ['name' => 'calculate', 'arguments' => ['expression' => $candidate]];
                }
            }
        }

        if (preg_match('/(几点|时间|日期|今天|现在)/u', $text) === 1) {
            return ['name' => 'current_time', 'arguments' => ['timezone' => 'Asia/Shanghai']];
        }

        return null;
    }

    protected static function replyText(string $text, ?string $toolResult): string
    {
        if ($toolResult !== null && $toolResult !== '') {
            return "工具返回结果：\n\n> {$toolResult}\n\n（演示模式：以上结果由本地 mock 模型配合 Agent 工具调用生成。）";
        }

        $quoted = $text === '' ? '（空消息）' : $text;

        return "你问的是：「{$quoted}」\n\n这是离线演示回复。设置 `AI_MOCK=0` 与 `AI_API_KEY` 后，同一个界面会由真实模型流式作答。";
    }
}
