<?php

declare(strict_types=1);

namespace LarmiasTest\ExceptionHandler;

use Larmias\Contracts\ContainerInterface;
use Larmias\ExceptionHandler\ExceptionHandler;
use Larmias\ExceptionHandler\ExceptionHandlerDispatcher;
use Larmias\ExceptionHandler\Render\JsonRender;
use Larmias\ExceptionHandler\ReportExceptionHandler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ExceptionHandlerTest extends TestCase
{
    public function testDispatcherChainsHandlersAndRespectsStopPropagation(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $dispatcher = new ExceptionHandlerDispatcher($container);
        $exception = new RuntimeException('boom');

        $first = new class extends ExceptionHandler {
            public function handle(Throwable $e, mixed $result, mixed $args = null): mixed
            {
                return ($result ?? '') . 'first';
            }
        };
        $second = new class extends ExceptionHandler {
            public function handle(Throwable $e, mixed $result, mixed $args = null): mixed
            {
                return $result . ':second';
            }
        };
        $third = new class extends ExceptionHandler {
            public function handle(Throwable $e, mixed $result, mixed $args = null): mixed
            {
                return $result . ':third';
            }

            public function isValid(Throwable $e): bool
            {
                return false;
            }
        };

        $this->assertSame('first:second', $dispatcher->dispatch($exception, [$first, $second, $third]));

        $stopper = new class extends ExceptionHandler {
            public function handle(Throwable $e, mixed $result, mixed $args = null): mixed
            {
                $this->stopPropagation();
                return 'stopped';
            }
        };
        $this->assertSame('stopped', $dispatcher->dispatch($exception, [$stopper, $second]));
    }

    public function testDispatcherResolvesClassesFromContainer(): void
    {
        $handler = new class extends ExceptionHandler {
            public function handle(Throwable $e, mixed $result, mixed $args = null): mixed
            {
                return 'handled';
            }
        };
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with('handler.id')->willReturn($handler);

        $this->assertSame('handled', (new ExceptionHandlerDispatcher($container))->dispatch(new RuntimeException(), ['handler.id']));
    }

    public function testReportHandlerLogsException(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('log')->with('error', $this->stringContains('RuntimeException'));

        $handler = new ReportExceptionHandler($logger);
        $exception = new RuntimeException('boom');

        $this->assertNull($handler->handle($exception, null));
    }

    public function testReportHandlerSkipsInvalidHandlers(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('log');
        $handler = new class($logger) extends ReportExceptionHandler {
            protected array $dontReport = [RuntimeException::class];
        };

        $handler->report(new RuntimeException('ignored'));
    }

    public function testJsonRender(): void
    {
        $render = new JsonRender(['ignore_vars' => ['token*']]);
        $render->addDataTableCallback('server', static fn () => ['token' => 'secret', 'path' => '/']);

        $json = $render->render(new RuntimeException('boom'));
        $data = json_decode($json, true);

        $this->assertSame('boom', $data['message']);
        $this->assertSame(RuntimeException::class, $data['exception']);
        $this->assertSame(['path' => '/'], $data['tables']['server']);
    }
}
