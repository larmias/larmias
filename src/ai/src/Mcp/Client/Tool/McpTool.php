<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Client\Tool;

use Closure;
use JsonException;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Client\Support\CallSequencer;
use Larmias\Ai\Mcp\Client\Support\McpClientAdapter;
use Larmias\Ai\Mcp\Client\Support\McpObserver;
use NeuronAI\Chat\Enums\SourceType;
use NeuronAI\Chat\Messages\ContentBlocks\AudioContent;
use NeuronAI\Chat\Messages\ContentBlocks\ContentBlockInterface;
use NeuronAI\Chat\Messages\ContentBlocks\FileContent;
use NeuronAI\Chat\Messages\ContentBlocks\ImageContent;
use NeuronAI\Chat\Messages\ContentBlocks\TextContent;
use NeuronAI\MCP\McpClient;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Tools\ToolPropertyFactory;
use Throwable;

use function array_filter;
use function array_map;
use function array_values;
use function basename;
use function is_array;
use function is_string;
use function json_encode;
use function microtime;
use function sprintf;
use function str_starts_with;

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
        protected ?McpObserver $observer = null,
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
     * @throws Throwable
     */
    public function __invoke(mixed ...$arguments): mixed
    {
        $tool = (string) ($this->item['name'] ?? '');
        $startedAt = microtime(true);

        try {
            $client = $this->client();
            $progress = function (array $params) use ($tool): void {
                $this->observer?->progress($this->server, $tool, $params);
            };

            $response = $this->sequencer->run(
                $this->server,
                // 只有管理器装配的适配器能接收 notifications/progress，其余客户端退回普通调用
                fn (): array => $client instanceof McpClientAdapter
                    ? $client->callToolWithProgress($tool, $arguments, $progress)
                    : $client->callTool($tool, $arguments)
            );
        } catch (Throwable $e) {
            // 锁缺失、HTTP 客户端配置等框架侧错误必须暴露，其余传输/协议异常才允许降级
            if ($e instanceof AiException) {
                throw $e;
            }

            $this->observer?->tool($this->server, $tool, $arguments, microtime(true) - $startedAt, null, $e);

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

        try {
            $blocks = array_map($this->contentBlock(...), array_values($content));

            // 规范要求服务端把结构化结果同时以文本重复一次，未重复时也要让模型看到
            if ($blocks === [] && is_array($result['structuredContent'] ?? null)) {
                $blocks = [new TextContent(json_encode($result['structuredContent'], JSON_THROW_ON_ERROR))];
            }
        } catch (Throwable $e) {
            // 内容块解析失败按工具错误处理，可选服务同样降级
            $this->observer?->tool($this->server, $tool, $arguments, microtime(true) - $startedAt, null, $e);

            if ($this->required) {
                throw $e;
            }

            return ToolOutput::error(sprintf(
                'MCP server [%s] tool [%s] returned malformed content: %s',
                $this->server,
                $tool,
                $e->getMessage()
            ));
        }

        $output = new ToolOutput($blocks, ($result['isError'] ?? false) === true);
        $this->observer?->tool($this->server, $tool, $arguments, microtime(true) - $startedAt, $output);

        return $output;
    }

    protected function client(): McpClient
    {
        $client = $this->client;

        if ($client instanceof Closure) {
            // 每次都向工具包要当前会话：refresh()/disconnect() 之后已交付的工具也要换到新会话
            $client = $client();
        }

        return $client;
    }

    /**
     * 协议里的文本、图片、音频、内嵌资源与资源链接映射为框架的内容块，
     * 其余按 JSON 文本交给模型。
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
            $type === 'resource' && is_array($item['resource'] ?? null) => $this->resourceBlock($item['resource']),
            $type === 'resource_link' => new TextContent($this->resourceLabel($item)),
            default => new TextContent(json_encode($item, JSON_THROW_ON_ERROR)),
        };
    }

    /**
     * @param array<string, mixed> $resource
     * @throws JsonException
     */
    protected function resourceBlock(array $resource): ContentBlockInterface
    {
        $mimeType = is_string($resource['mimeType'] ?? null) ? $resource['mimeType'] : null;
        $uri = is_string($resource['uri'] ?? null) ? $resource['uri'] : '';

        if (is_string($resource['text'] ?? null)) {
            return new TextContent($resource['text']);
        }

        if (is_string($resource['blob'] ?? null)) {
            if ($mimeType !== null && str_starts_with($mimeType, 'image/')) {
                return new ImageContent($resource['blob'], SourceType::BASE64, $mimeType);
            }

            if ($mimeType !== null && str_starts_with($mimeType, 'audio/')) {
                return new AudioContent($resource['blob'], SourceType::BASE64, $mimeType);
            }

            return new FileContent(
                $resource['blob'],
                SourceType::BASE64,
                $mimeType,
                $uri !== '' ? basename($uri) : null
            );
        }

        return new TextContent(json_encode($resource, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $item
     */
    protected function resourceLabel(array $item): string
    {
        $name = is_string($item['name'] ?? null) ? $item['name'] : '';
        $uri = is_string($item['uri'] ?? null) ? $item['uri'] : '';
        $mimeType = is_string($item['mimeType'] ?? null) ? $item['mimeType'] : '';
        $description = is_string($item['description'] ?? null) ? $item['description'] : '';

        return sprintf(
            'Resource: %s%s%s%s',
            $name !== '' ? $name . ' ' : '',
            $uri,
            $mimeType !== '' ? ' [' . $mimeType . ']' : '',
            $description !== '' ? ' - ' . $description : ''
        );
    }
}
