<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Http\HttpClientFactory;
use Larmias\Ai\Mcp\Client\McpManager;
use Larmias\Ai\Mcp\Client\Support\McpClientAdapter;
use Larmias\Config\Config;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\Sync\LockerInterface;
use Larmias\Di\Container;
use LarmiasTest\Ai\Fixtures\FakeLocker;
use LarmiasTest\Ai\Fixtures\StubMcpTransport;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('unit')]
/**
 * MCP 客户端的 roots / sampling 反向请求处理。
 *
 * @internal
 * @coversNothing
 */
class McpClientReverseRequestTest extends TestCase
{
    public function testRootsCapabilityIsDeclared(): void
    {
        $transport = new StubMcpTransport();

        $manager = $this->manager($transport);
        $manager->setRoots('docs', [['uri' => 'file:///workspace', 'name' => 'workspace']]);
        $manager->client('docs');

        $initialize = $this->sent($transport, 'initialize');

        $this->assertSame(
            ['listChanged' => false],
            $initialize['params']['capabilities']['roots']
        );
    }

    public function testServerRootsRequestIsAnswered(): void
    {
        $transport = (new StubMcpTransport())->on('tools/call', static fn (array $request): array => [
            ['jsonrpc' => '2.0', 'id' => 99, 'method' => 'roots/list', 'params' => []],
            StubMcpTransport::reply($request, ['content' => [['type' => 'text', 'text' => 'done']]]),
        ]);

        $manager = $this->manager($transport);
        $manager->setRoots('docs', [['uri' => 'file:///workspace']]);

        $client = $manager->client('docs');
        $this->assertInstanceOf(McpClientAdapter::class, $client);

        $result = $client->request('tools/call', ['name' => 'echo', 'arguments' => []]);

        $this->assertSame('done', $result['result']['content'][0]['text']);

        $answer = $this->sentById($transport, 99);

        $this->assertSame(['roots' => [['uri' => 'file:///workspace']]], $answer['result']);
    }

    public function testSamplingHandlerIsDeclaredAndAnswered(): void
    {
        $transport = (new StubMcpTransport())->on('tools/call', static fn (array $request): array => [
            ['jsonrpc' => '2.0', 'id' => 77, 'method' => 'sampling/createMessage', 'params' => ['maxTokens' => 16]],
            StubMcpTransport::reply($request, ['content' => [['type' => 'text', 'text' => 'done']]]),
        ]);

        $manager = $this->manager($transport);
        $manager->onClientRequest(
            'docs',
            'sampling/createMessage',
            static fn (array $params): array => [
                'role' => 'assistant',
                'content' => ['type' => 'text', 'text' => 'summary'],
                'model' => 'stub',
            ]
        );

        $client = $manager->client('docs');
        $this->assertInstanceOf(McpClientAdapter::class, $client);

        $client->request('tools/call', ['name' => 'echo', 'arguments' => []]);

        $initialize = $this->sent($transport, 'initialize');

        $this->assertArrayHasKey('sampling', $initialize['params']['capabilities']);

        $answer = $this->sentById($transport, 77);

        $this->assertSame('summary', $answer['result']['content']['text']);
    }

    public function testUnsupportedServerRequestIsRejected(): void
    {
        $transport = (new StubMcpTransport())->on('tools/call', static fn (array $request): array => [
            ['jsonrpc' => '2.0', 'id' => 55, 'method' => 'elicitation/create', 'params' => []],
            StubMcpTransport::reply($request, ['content' => [['type' => 'text', 'text' => 'done']]]),
        ]);

        $client = $this->manager($transport)->client('docs');
        $this->assertInstanceOf(McpClientAdapter::class, $client);

        $client->request('tools/call', ['name' => 'echo', 'arguments' => []]);

        $answer = $this->sentById($transport, 55);

        $this->assertSame(-32601, $answer['error']['code']);
    }

    /**
     * @return array<string, mixed>
     */
    protected function sent(StubMcpTransport $transport, string $method): array
    {
        foreach ($transport->getSent() as $message) {
            if (($message['method'] ?? null) === $method) {
                return $message;
            }
        }

        $this->fail('No sent message with method ' . $method);
    }

    /**
     * @return array<string, mixed>
     */
    protected function sentById(StubMcpTransport $transport, int $id): array
    {
        foreach ($transport->getSent() as $message) {
            if (($message['id'] ?? null) === $id && ! isset($message['method'])) {
                return $message;
            }
        }

        $this->fail('No sent response with id ' . $id);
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
