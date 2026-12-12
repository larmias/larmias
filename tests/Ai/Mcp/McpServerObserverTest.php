<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Mcp\Server\Events\McpServerRequestEvent;
use Larmias\Ai\Mcp\Server\Events\McpServerToolEvent;
use Larmias\Ai\Mcp\Server\Events\McpSessionEvent;
use Larmias\Ai\Mcp\Server\Protocol\McpProtocol;
use Larmias\Ai\Mcp\Server\Protocol\McpServerObserver;
use Larmias\Ai\Mcp\Server\Registry\PromptRegistry;
use Larmias\Ai\Mcp\Server\Registry\ResourceRegistry;
use Larmias\Ai\Mcp\Server\Registry\ToolRegistry;
use Larmias\Ai\Mcp\Server\Session\ArraySessionStore;
use Larmias\Di\Container;
use LarmiasTest\Ai\Mcp\Server\Fixtures\EchoTool;
use LarmiasTest\Ai\Mcp\Server\Fixtures\FailingTool;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\AbstractLogger;
use Stringable;

use function array_filter;
use function array_values;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class McpServerObserverTest extends TestCase
{
    public function testRequestAndToolEventsAreDispatched(): void
    {
        $dispatcher = new class implements EventDispatcherInterface {
            /**
             * @var array<int, object>
             */
            public array $events = [];

            public function dispatch(object $event): object
            {
                $this->events[] = $event;

                return $event;
            }
        };

        $logger = new class extends AbstractLogger {
            /**
             * @var array<int, array{level: mixed, message: string}>
             */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message];
            }
        };

        $protocol = $this->protocol(new McpServerObserver($logger, $dispatcher), false);

        $protocol->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        $protocol->handle([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => ['name' => 'echo', 'arguments' => ['text' => 'hi']],
        ]);
        $protocol->handle([
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => ['name' => 'fail', 'arguments' => []],
        ]);
        $protocol->handle(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'unknown/method']);
        $protocol->handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);

        $requests = array_values(array_filter(
            $dispatcher->events,
            static fn (object $event): bool => $event instanceof McpServerRequestEvent
        ));

        $this->assertCount(4, $requests);
        $this->assertSame('tools/list', $requests[0]->method);
        $this->assertSame(1, $requests[0]->id);
        $this->assertNull($requests[0]->sessionId);
        $this->assertTrue($requests[0]->success);
        $this->assertGreaterThanOrEqual(0.0, $requests[0]->duration);
        $this->assertFalse($requests[3]->success);

        $tools = array_values(array_filter(
            $dispatcher->events,
            static fn (object $event): bool => $event instanceof McpServerToolEvent
        ));

        $this->assertCount(2, $tools);
        $this->assertSame('echo', $tools[0]->tool);
        $this->assertFalse($tools[0]->isError);
        $this->assertSame('fail', $tools[1]->tool);
        $this->assertTrue($tools[1]->isError);

        $warnings = array_filter(
            $logger->records,
            static fn (array $record): bool => $record['level'] === 'warning'
        );

        $this->assertCount(6, $logger->records);
        $this->assertCount(2, $warnings);
    }

    public function testSessionEventsAreDispatched(): void
    {
        $dispatcher = new class implements EventDispatcherInterface {
            /**
             * @var array<int, object>
             */
            public array $events = [];

            public function dispatch(object $event): object
            {
                $this->events[] = $event;

                return $event;
            }
        };

        $protocol = $this->protocol(new McpServerObserver(null, $dispatcher), true);

        $result = $protocol->handle([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-06-18'],
        ]);

        $this->assertNotNull($result['session']);
        $protocol->endSession($result['session']->id);

        $sessions = array_values(array_filter(
            $dispatcher->events,
            static fn (object $event): bool => $event instanceof McpSessionEvent
        ));

        $this->assertCount(2, $sessions);
        $this->assertSame('created', $sessions[0]->action);
        $this->assertSame('closed', $sessions[1]->action);
        $this->assertSame($result['session']->id, $sessions[0]->sessionId);
    }

    public function testProtocolWorksWithoutObserver(): void
    {
        $protocol = $this->protocol(null, false);

        $result = $protocol->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']);

        $this->assertSame([], $result['payload']['result']);
    }

    protected function protocol(?McpServerObserver $observer, bool $sessionEnabled): McpProtocol
    {
        $container = new Container();
        $registry = new ToolRegistry($container);
        $registry->registerClass(EchoTool::class);
        $registry->registerClass(FailingTool::class);

        return new McpProtocol(
            $registry,
            new ResourceRegistry($container),
            new PromptRegistry($container),
            new ArraySessionStore(60),
            $sessionEnabled,
            ['name' => 'test', 'version' => '1.0.0'],
            ['2025-06-18'],
            50,
            null,
            $observer
        );
    }
}
