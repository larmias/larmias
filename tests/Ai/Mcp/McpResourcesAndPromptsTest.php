<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Server\Message\ResourceTemplate;
use Larmias\Ai\Mcp\Server\Protocol\ErrorCode;
use Larmias\Ai\Mcp\Server\Protocol\McpProtocol;
use Larmias\Ai\Mcp\Server\Registry\PromptRegistry;
use Larmias\Ai\Mcp\Server\Registry\ResourceRegistry;
use Larmias\Ai\Mcp\Server\Registry\ToolRegistry;
use Larmias\Ai\Mcp\Server\Session\ArraySessionStore;
use Larmias\Di\Container;
use LarmiasTest\Ai\Mcp\Server\Fixtures\GreetPrompt;
use LarmiasTest\Ai\Mcp\Server\Fixtures\ReadmeResource;
use LarmiasTest\Ai\Mcp\Server\Fixtures\TemplatedResource;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class McpResourcesAndPromptsTest extends TestCase
{
    public function testInitializeAdvertisesResourcesAndPrompts(): void
    {
        $result = $this->protocol()->handle($this->request('initialize', [
            'protocolVersion' => '2025-06-18',
        ]));

        $capabilities = $result['payload']['result']['capabilities'];

        $this->assertArrayHasKey('resources', $capabilities);
        $this->assertArrayHasKey('prompts', $capabilities);
    }

    public function testResourcesListAndRead(): void
    {
        $list = $this->protocol()->handle($this->request('resources/list'));

        $this->assertSame('file:///readme', $list['payload']['result']['resources'][0]['uri']);

        $read = $this->protocol()->handle($this->request('resources/read', ['uri' => 'file:///readme']));

        $this->assertSame('hello resource', $read['payload']['result']['contents'][0]['text']);
    }

    public function testResourceTemplatesList(): void
    {
        $result = $this->protocol()->handle($this->request('resources/templates/list'));

        $this->assertSame('file:///logs/{name}', $result['payload']['result']['resourceTemplates'][0]['uriTemplate']);
    }

    public function testUnknownResourceReturnsResourceNotFound(): void
    {
        $result = $this->protocol()->handle($this->request('resources/read', ['uri' => 'file:///missing']));

        $this->assertSame(ErrorCode::RESOURCE_NOT_FOUND, $result['payload']['error']['code']);
    }

    public function testResourceTemplateUriIsReadable(): void
    {
        $result = $this->protocol()->handle($this->request('resources/read', [
            'uri' => 'file:///logs/app.log',
        ]));

        $this->assertSame('log: app.log', $result['payload']['result']['contents'][0]['text']);
    }

    public function testTemplateWithReservedExpansionMatchesMultipleSegments(): void
    {
        $result = $this->protocol()->handle($this->request('resources/read', [
            'uri' => 'file:///files/a/b/c.txt',
        ]));

        $this->assertSame(
            'templated: file:///files/a/b/c.txt',
            $result['payload']['result']['contents'][0]['text']
        );
    }

    public function testTemplateWithMultipleVariables(): void
    {
        $result = $this->protocol()->handle($this->request('resources/read', [
            'uri' => 'file:///users/42/avatar',
        ]));

        $this->assertSame(
            'templated: file:///users/42/avatar',
            $result['payload']['result']['contents'][0]['text']
        );
    }

    public function testTemplateLiteralCharactersAreEscaped(): void
    {
        $hit = $this->protocol()->handle($this->request('resources/read', ['uri' => 'file:///a.b/7']));

        $this->assertSame('templated: file:///a.b/7', $hit['payload']['result']['contents'][0]['text']);

        // 模板里的 . 是字面量，不能匹配任意字符
        $miss = $this->protocol()->handle($this->request('resources/read', ['uri' => 'file:///axb/7']));

        $this->assertSame(ErrorCode::RESOURCE_NOT_FOUND, $miss['payload']['error']['code']);
    }

    public function testTemplateWithoutHandlerIsNotReadable(): void
    {
        $registry = new ResourceRegistry(new Container());
        $registry->registerTemplate(new ResourceTemplate('file:///ghost/{id}', 'Ghost'));

        $this->expectException(AiException::class);

        $registry->read('file:///ghost/1');
    }

    public function testPromptsListAndGet(): void
    {
        $list = $this->protocol()->handle($this->request('prompts/list'));

        $this->assertSame('greet', $list['payload']['result']['prompts'][0]['name']);

        $get = $this->protocol()->handle($this->request('prompts/get', [
            'name' => 'greet',
            'arguments' => ['name' => 'Ada'],
        ]));

        $this->assertSame('Hello Ada', $get['payload']['result']['messages'][0]['content']['text']);
    }

    public function testPromptRequiresDeclaredArgument(): void
    {
        $result = $this->protocol()->handle($this->request('prompts/get', [
            'name' => 'greet',
            'arguments' => [],
        ]));

        $this->assertSame(ErrorCode::INVALID_PARAMS, $result['payload']['error']['code']);
    }

    public function testUnknownPromptReturnsInvalidParams(): void
    {
        $result = $this->protocol()->handle($this->request('prompts/get', ['name' => 'missing']));

        $this->assertSame(ErrorCode::INVALID_PARAMS, $result['payload']['error']['code']);
    }

    protected function protocol(): McpProtocol
    {
        $container = new Container();

        $resources = new ResourceRegistry($container);
        $resources->registerClass(ReadmeResource::class);
        $resources->registerClass(TemplatedResource::class);

        $prompts = new PromptRegistry($container);
        $prompts->registerClass(GreetPrompt::class);

        return new McpProtocol(
            new ToolRegistry($container),
            $resources,
            $prompts,
            new ArraySessionStore(60),
            false,
            ['name' => 'test', 'version' => '1.0.0'],
            ['2025-06-18']
        );
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    protected function request(string $method, array $params = [], int $id = 1): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => $params,
        ];
    }
}
