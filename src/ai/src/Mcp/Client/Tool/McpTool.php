<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Client\Tool;

use Closure;
use JsonException;
use Larmias\Ai\Mcp\Client\Support\CallSequencer;
use NeuronAI\Chat\Enums\SourceType;
use NeuronAI\Chat\Messages\ContentBlocks\AudioContent;
use NeuronAI\Chat\Messages\ContentBlocks\ContentBlockInterface;
use NeuronAI\Chat\Messages\ContentBlocks\ImageContent;
use NeuronAI\Chat\Messages\ContentBlocks\TextContent;
use NeuronAI\MCP\McpClient;
use NeuronAI\MCP\McpException;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Tools\ToolPropertyFactory;

use function array_filter;
use function array_map;
use function array_values;
use function is_array;
use function is_string;
use function json_encode;
use function sprintf;

use const JSON_THROW_ON_ERROR;

/**
 * 远端 MCP 工具的本地代理。
 *
 * 与 neuron 自带的 McpTool 有两处不同：工具名可以加前缀，避免多个服务重名；
 * 调用经 CallSequencer 串行化，保证同一会话的请求帧不会被并发交错。
 * 客户端按需解析，工具包装配阶段不会建立连接。
 */
class McpTool extends Tool
{
    /**
     * 客户端实例或延迟创建回调。
     *
     * @var Closure():McpClient|McpClient
     */
    protected Closure|McpClient $client;

    /**
     * @param Closure():McpClient|McpClient $client 客户端实例或延迟创建回调
     * @param array<string, mixed> $item 远端 tools/list 返回的单条工具描述
     * @param array<int, mixed> $annotations
     */
    public function __construct(
        Closure|McpClient $client,
        protected CallSequencer $sequencer,
        protected string $server,
        protected array $item,
        string $name,
        ?string $description = null,
        array $annotations = [],
        protected bool $required = true,
    ) {
        $this->client = $client;
        $this->name = $name;
        $this->description = $description;
        $this->annotations = $annotations;

        foreach (ToolPropertyFactory::fromSchema($item['inputSchema'] ?? []) as $property) {
            $this->addProperty($property);
        }
    }

    /**
     * @throws McpException
     * @throws JsonException
     */
    public function __invoke(mixed ...$arguments): mixed
    {
        $tool = (string) ($this->item['name'] ?? '');

        try {
            $client = $this->client();
            $response = $this->sequencer->run(
                $this->server,
                fn (): array => $client->callTool($tool, $arguments)
            );
        } catch (JsonException|McpException $e) {
            if ($this->required) {
                throw $e;
            }

            return ToolOutput::error(sprintf(
                'MCP server [%s] tool [%s] failed: %s',
                $this->server,
                $tool,
                $e->getMessage()
            ));
        }

        $result = is_array($response['result'] ?? null) ? $response['result'] : [];
        $content = is_array($result['content'] ?? null) ? array_filter($result['content'], is_array(...)) : [];
        $blocks = array_map($this->contentBlock(...), array_values($content));

        // 规范要求服务端把结构化结果同时以文本重复一次，未重复时也要让模型看到
        if ($blocks === [] && is_array($result['structuredContent'] ?? null)) {
            $blocks = [new TextContent(json_encode($result['structuredContent'], JSON_THROW_ON_ERROR))];
        }

        return new ToolOutput($blocks, ($result['isError'] ?? false) === true);
    }

    protected function client(): McpClient
    {
        $client = $this->client;

        if ($client instanceof Closure) {
            $client = $this->client = $client();
        }

        return $client;
    }

    /**
     * 协议里的文本、图片、音频内容映射为框架的内容块，其余按 JSON 文本交给模型。
     *
     * @param array<string, mixed> $item
     * @throws JsonException
     */
    protected function contentBlock(array $item): ContentBlockInterface
    {
        $type = $item['type'] ?? null;
        $data = $item['data'] ?? null;
        $mimeType = $item['mimeType'] ?? null;
        $isBinary = is_string($data) && is_string($mimeType);

        return match (true) {
            $type === 'text' && is_string($item['text'] ?? null) => new TextContent($item['text']),
            $type === 'image' && $isBinary => new ImageContent($data, SourceType::BASE64, $mimeType),
            $type === 'audio' && $isBinary => new AudioContent($data, SourceType::BASE64, $mimeType),
            default => new TextContent(json_encode($item, JSON_THROW_ON_ERROR)),
        };
    }
}
