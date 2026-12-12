<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Http\HttpClientFactory;
use Larmias\Ai\Mcp\Client\McpManager;
use Larmias\Config\Config;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\Sync\LockerInterface;
use Larmias\Di\Container;
use LarmiasTest\Ai\Fixtures\FakeLocker;
use LarmiasTest\Ai\Fixtures\StubMcpTransport;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;
use stdClass;

use function array_column;
use function str_contains;

#[Group('unit')]
/**
 * MCP 客户端的 resources / prompts 能力。
 *
 * @internal
 * @coversNothing
 */
class McpClientResourcesAndPromptsTest extends TestCase
{
    public function testResourcesAreListedWithPagination(): void
    {
        $transport = (new StubMcpTransport())->on('resources/list', static function (array $request): array {
            $cursor = $request['params']['cursor'] ?? null;

            if ($cursor === null) {
                return StubMcpTransport::reply($request, [
                    'resources' => [['uri' => 'file:///a.txt', 'name' => 'A', 'mimeType' => 'text/plain']],
                    'nextCursor' => 'page-2',
                ]);
            }

            return StubMcpTransport::reply($request, [
                'resources' => [['uri' => 'file:///b.txt', 'name' => 'B', 'mimeType' => 'text/plain']],
            ]);
        });

        $resources = $this->manager($transport)->resources('docs');

        $this->assertSame(['file:///a.txt', 'file:///b.txt'], array_column($resources, 'uri'));
        $transport->assertMethodSent('resources/list', 2);
    }

    public function testResourceTemplatesAreListed(): void
    {
        $transport = (new StubMcpTransport())->on(
            'resources/templates/list',
            static fn (array $request): array => StubMcpTransport::reply($request, [
                'resourceTemplates' => [['uriTemplate' => 'file:///logs/{name}', 'name' => 'Logs']],
            ])
        );

        $templates = $this->manager($transport)->resourceTemplates('docs');

        $this->assertSame('file:///logs/{name}', $templates[0]['uriTemplate']);
    }

    public function testResourceIsRead(): void
    {
        $transport = (new StubMcpTransport())->on(
            'resources/read',
            static fn (array $request): array => StubMcpTransport::reply($request, [
                'contents' => [[
                    'uri' => $request['params']['uri'],
                    'mimeType' => 'text/plain',
                    'text' => 'hello',
                ]],
            ])
        );

        $contents = $this->manager($transport)->readResource('docs', 'file:///a.txt');

        $this->assertCount(1, $contents);
        $this->assertSame('file:///a.txt', $contents[0]['uri']);
        $this->assertSame('hello', $contents[0]['text']);
    }

    public function testPromptsAreListedAndFetched(): void
    {
        $captured = null;

        $transport = (new StubMcpTransport())
            ->on(
                'prompts/list',
                static fn (array $request): array => StubMcpTransport::reply($request, [
                    'prompts' => [[
                        'name' => 'greet',
                        'description' => 'Greet a person',
                        'arguments' => [['name' => 'name', 'required' => true]],
                    ]],
                ])
            )
            ->on('prompts/get', static function (array $request) use (&$captured): array {
                $captured = $request['params']['arguments'] ?? null;

                return StubMcpTransport::reply($request, [
                    'description' => 'Greet a person',
                    'messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => 'Hello']]],
                ]);
            });

        $manager = $this->manager($transport);

        $this->assertSame('greet', $manager->prompts('docs')[0]['name']);

        $result = $manager->getPrompt('docs', 'greet', ['name' => 'larmias']);

        $this->assertSame('user', $result['messages'][0]['role']);
        $this->assertSame(['name' => 'larmias'], $captured);
    }

    public function testPromptArgumentsDefaultToObject(): void
    {
        $captured = null;

        $transport = (new StubMcpTransport())->on('prompts/get', static function (array $request) use (&$captured): array {
            $captured = $request['params']['arguments'] ?? null;

            return StubMcpTransport::reply($request, ['messages' => []]);
        });

        $this->manager($transport)->getPrompt('docs', 'greet');

        $this->assertInstanceOf(stdClass::class, $captured);
    }

    public function testServerErrorIsWrappedAsAiException(): void
    {
        $transport = (new StubMcpTransport())->on(
            'resources/read',
            static fn (array $request): array => StubMcpTransport::fail($request, -32002, 'Resource not found')
        );

        try {
            $this->manager($transport)->readResource('docs', 'file:///missing.txt');
            $this->fail('Expected AiException.');
        } catch (AiException $e) {
            $this->assertTrue(str_contains($e->getMessage(), 'resources/read'));
            $this->assertTrue(str_contains($e->getMessage(), 'Resource not found'));
        }
    }

    public function testRepeatedCursorIsRejected(): void
    {
        $transport = (new StubMcpTransport())->on(
            'prompts/list',
            static fn (array $request): array => StubMcpTransport::reply($request, [
                'prompts' => [],
                'nextCursor' => 'same',
            ])
        );

        $this->expectException(AiException::class);

        $this->manager($transport)->prompts('docs');
    }

    protected function manager(StubMcpTransport $transport): McpManager
    {
        $config = new Config([
            'ai' => [
                'mcp' => [
                    'client' => ['timeout' => 30],
                    'servers' => ['docs' => ['transport' => $transport]],
                ],
                'http' => ['client' => 'curl'],
            ],
        ]);

        $container = new Container();
        $container->bind(ConfigInterface::class, $config);
        $container->bind(LockerInterface::class, new FakeLocker());

        return new McpManager($container, $config, new HttpClientFactory($container, $config));
    }
}
