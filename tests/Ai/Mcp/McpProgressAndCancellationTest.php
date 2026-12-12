<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Mcp\Server\Contracts\NotificationSenderInterface;
use Larmias\Ai\Mcp\Server\Http\Sse\SseHub;
use Larmias\Ai\Mcp\Server\Http\Sse\SseNotificationSender;
use Larmias\Ai\Mcp\Server\Protocol\McpProtocol;
use Larmias\Ai\Mcp\Server\Registry\PromptRegistry;
use Larmias\Ai\Mcp\Server\Registry\ResourceRegistry;
use Larmias\Ai\Mcp\Server\Registry\ToolRegistry;
use Larmias\Ai\Mcp\Server\Session\ArraySessionStore;
use Larmias\Di\Container;
use Larmias\HttpServer\Contracts\SseHandlerInterface;
use LarmiasTest\Ai\Mcp\Server\Fixtures\ProgressTool;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;
use Stringable;

use function json_decode;

use const JSON_THROW_ON_ERROR;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class McpProgressAndCancellationTest extends TestCase
{
    public function testToolProgressIsForwarded(): void
    {
        $sender = new class implements NotificationSenderInterface {
            /**
             * @var array<int, array<string, mixed>>
             */
            public array $messages = [];

            public function send(array $message): void
            {
                $this->messages[] = $message;
            }
        };

        $result = $this->protocol()->handle([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'progress',
                'arguments' => [],
                '_meta' => ['progressToken' => 'token-1'],
            ],
        ], null, $sender);

        $this->assertSame('done', $result['payload']['result']['content'][0]['text']);
        $this->assertCount(1, $sender->messages);
        $this->assertSame('notifications/progress', $sender->messages[0]['method']);
        $this->assertSame('token-1', $sender->messages[0]['params']['progressToken']);
        $this->assertSame(0.5, $sender->messages[0]['params']['progress']);
    }

    public function testCancelledNotificationStopsContextualTool(): void
    {
        $protocol = $this->protocol();

        $protocol->handle([
            'jsonrpc' => '2.0',
            'method' => 'notifications/cancelled',
            'params' => ['requestId' => 7],
        ]);

        $result = $protocol->handle([
            'jsonrpc' => '2.0',
            'id' => 7,
            'method' => 'tools/call',
            'params' => ['name' => 'progress', 'arguments' => []],
        ]);

        $this->assertSame('cancelled', $result['payload']['result']['content'][0]['text']);
    }

    public function testSseHubPublishesAndDetaches(): void
    {
        $handler = new class implements SseHandlerInterface {
            /**
             * @var array<int, string>
             */
            public array $writes = [];

            public function write(string|Stringable $data): bool
            {
                $this->writes[] = (string) $data;

                return true;
            }

            /**
             * @param array<int, mixed>|string|Stringable $data
             */
            public function send(array|string|Stringable $data): bool
            {
                return $this->write((string) (is_array($data) ? json_encode($data, JSON_THROW_ON_ERROR) : $data));
            }

            public function end(string|Stringable $data = ''): void
            {
                $this->writes[] = (string) $data;
            }

            public function isEnd(): bool
            {
                return false;
            }
        };

        $hub = new SseHub();
        $hub->attach('session', $handler);
        $hub->publish('session', ['jsonrpc' => '2.0', 'method' => 'notifications/progress']);

        $this->assertCount(1, $handler->writes);
        $this->assertStringContainsString('event: message', $handler->writes[0]);
        $decoded = json_decode(trim((string) substr($handler->writes[0], (int) strpos($handler->writes[0], 'data: ') + 6)), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('notifications/progress', $decoded['method']);

        $hub->detach('session', $handler);
        $hub->publish('session', ['jsonrpc' => '2.0', 'method' => 'notifications/progress']);

        $this->assertCount(1, $handler->writes);
        $this->assertSame(0, $hub->count());
    }

    public function testSseNotificationSenderWritesMessageEvent(): void
    {
        $handler = new class implements SseHandlerInterface {
            /**
             * @var array<int, string>
             */
            public array $writes = [];

            public function write(string|Stringable $data): bool
            {
                $this->writes[] = (string) $data;

                return true;
            }

            /**
             * @param array<int, mixed>|string|Stringable $data
             */
            public function send(array|string|Stringable $data): bool
            {
                return true;
            }

            public function end(string|Stringable $data = ''): void
            {
            }

            public function isEnd(): bool
            {
                return false;
            }
        };

        (new SseNotificationSender($handler))->send(['jsonrpc' => '2.0', 'method' => 'notifications/progress']);

        $this->assertCount(1, $handler->writes);
        $this->assertStringContainsString('event: message', $handler->writes[0]);
        $this->assertStringContainsString('"method":"notifications/progress"', $handler->writes[0]);
    }

    protected function protocol(): McpProtocol
    {
        $container = new Container();
        $tools = new ToolRegistry($container);
        $tools->registerClass(ProgressTool::class);

        return new McpProtocol(
            $tools,
            new ResourceRegistry($container),
            new PromptRegistry($container),
            new ArraySessionStore(60),
            false,
            ['name' => 'test', 'version' => '1.0.0'],
            ['2025-06-18']
        );
    }
}
