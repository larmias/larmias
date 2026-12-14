<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Workerman;

use Larmias\Contracts\ProtocolInterface;
use Larmias\Engine\Constants;
use Larmias\Engine\Contracts\KernelInterface;
use Larmias\Engine\WorkerMan\Context;
use Larmias\Engine\WorkerMan\Coroutine;
use Larmias\Engine\WorkerMan\Driver;
use Larmias\Engine\WorkerMan\Http\Request;
use Larmias\Engine\WorkerMan\Http\Response;
use Larmias\Engine\WorkerMan\Protocol\ProtocolAdapter;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request as WorkerRequest;
use Workerman\Protocols\Http\Response as WorkerResponse;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class WorkerManRuntimeTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function testChunkedWriteAndEnd(): void
    {
        $sent = [];
        $state = ['closed' => false];
        $connection = $this->makeConnection($sent, $state);

        $response = new Response($connection);
        $this->assertTrue($response->write('a'));
        $this->assertTrue($response->write('b'));
        $response->end();

        $this->assertInstanceOf(WorkerResponse::class, $sent[0]);
        $this->assertStringContainsString('Transfer-Encoding: chunked', (string)$sent[0]);
        $this->assertSame("1\r\na\r\n", (string)$sent[1]);
        $this->assertSame("1\r\nb\r\n", (string)$sent[2]);
        $this->assertSame("0\r\n\r\n", (string)$sent[3]);
        $this->assertFalse($state['closed']);
    }

    public function testEventStreamWriteAndEnd(): void
    {
        $sent = [];
        $state = ['closed' => false];
        $connection = $this->makeConnection($sent, $state);

        $response = new Response($connection);
        $response->header('content-type', 'text/event-stream; charset=utf-8');
        $this->assertTrue($response->write('data: hello'));
        $response->end();

        $this->assertIsString($sent[0]);
        $this->assertStringContainsString('Content-Type: text/event-stream', $sent[0]);
        $this->assertStringEndsWith("\r\n\r\n", $sent[0]);
        $this->assertSame('data: hello', $sent[1]);
        $this->assertCount(2, $sent);
        $this->assertTrue($state['closed']);
    }

    public function testRequestServerAndSchema(): void
    {
        $workerRequest = new WorkerRequest("GET /hello?a=1 HTTP/1.1\r\nHost: example.com\r\n\r\n");
        $request = new Request($workerRequest);

        $this->assertSame('GET', $request->server('request_method'));
        $this->assertSame('/hello?a=1', $request->server('request_uri'));
        $this->assertSame('a=1', $request->server('query_string'));
        $this->assertSame('HTTP/1.1', $request->server('server_protocol'));
        $this->assertSame('example.com', $request->server('http_host'));
        $this->assertSame('http', $request->schema());
        $this->assertSame('http', $request->server('https') === 'on' ? 'https' : 'http');
    }

    public function testContextAndCoroutineOutsideFiber(): void
    {
        $context = new Context();
        $context->set('k', 'v');
        $this->assertSame('v', $context->get('k'));
        $this->assertFalse($context->inFiber());
        $this->assertFalse($context->inCoroutine());
        $context->clear();

        $coroutine = new Coroutine();
        $this->assertFalse($coroutine->isCoroutine());
        $this->assertSame(-1, $coroutine->id());
        $this->assertFalse($coroutine->isFiber());
    }

    public function testProtocolAdapterActivateWorker(): void
    {        $protocol = new class implements ProtocolInterface {
            public function input(mixed $data): int
            {
                return strlen((string)$data);
            }

            public function pack(mixed $data): string
            {
                return (string)$data;
            }

            public function unpack(string $data): mixed
            {
                return $data;
            }
        };

        $worker = new stdClass();
        ProtocolAdapter::bindWorker($worker, $protocol);
        ProtocolAdapter::activateWorker($worker);

        $packed = ProtocolAdapter::encode('hello');
        $this->assertSame('hello', $packed);
        $this->assertSame('hello', ProtocolAdapter::decode($packed));
        $this->assertSame(strlen($packed), ProtocolAdapter::input($packed));
    }

    public function testDriverWorkerModeRejectsEmptyWorkers(): void
    {
        /** @var KernelInterface&MockInterface $kernel */
        $kernel = Mockery::mock(KernelInterface::class);
        $kernel->shouldReceive('getWorkers')->andReturn([]);

        $driver = new Driver();
        $driver->setSettings([Constants::OPTION_MODE => Constants::MODE_WORKER]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No worker configured for MODE_WORKER');
        $driver->run($kernel);
    }

    public function testDriverWorkerModeRejectsNonProcessWorker(): void
    {
        /** @var KernelInterface&MockInterface $kernel */
        $kernel = Mockery::mock(KernelInterface::class);
        $kernel->shouldReceive('getWorkers')->andReturn(['main' => new stdClass()]);

        $driver = new Driver();
        $driver->setSettings([Constants::OPTION_MODE => Constants::MODE_WORKER]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MODE_WORKER only supports');
        $driver->run($kernel);
    }

    /**
     * @param array<int, mixed> $sent
     * @param array{closed: bool} $state
     * @return TcpConnection
     */
    private function makeConnection(array &$sent, array &$state): TcpConnection
    {
        /** @var TcpConnection&MockInterface $connection */
        $connection = Mockery::mock(TcpConnection::class);
        $connection->shouldReceive('send')->andReturnUsing(function (mixed $data) use (&$sent): bool {
            $sent[] = $data;
            return true;
        });
        $connection->shouldReceive('close')->andReturnUsing(function () use (&$state): bool {
            $state['closed'] = true;
            return true;
        });

        return $connection;
    }
}
