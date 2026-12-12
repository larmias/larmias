<?php

declare(strict_types=1);

namespace LarmiasTest\Middleware;

use Larmias\Config\Config;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\PipelineInterface;
use Larmias\Middleware\CoreMiddleware;
use Larmias\Middleware\PriorityMiddleware;
use Larmias\Pipeline\Pipeline;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

use function Larmias\Support\make;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class MiddlewareTest extends TestCase
{
    public function testImport(): void
    {
        /** @var CoreMiddleware $middleware */
        $middleware = make(CoreMiddleware::class);
        $middleware->import([
            'test1',
            'test2',
            'test3' => 1,
        ]);
        $middleware->import([
            'test4',
            'test5',
            'test6' => 1,
        ]);
        $this->assertCount(6, $middleware->all());
    }

    public function testAliasWithArgumentsIsResolvedBeforeSplitting(): void
    {
        $trace = [];
        $fixture = new TraceMiddlewareFixture($trace);
        $core = $this->makeCore(new Config([
            'middleware' => ['alias' => ['short' => TraceMiddlewareFixture::class . ':a,b']],
        ]), $fixture);
        $core->import(['short']);

        $result = $core->dispatch('start', static fn ($value) => $value . ':end');

        $this->assertSame('start:end', $result);
        $this->assertSame([['start', ['a', 'b']]], $trace);
    }

    public function testPriorityOrderingAndClosureMiddleware(): void
    {
        $trace = [];
        $fixture = new TraceMiddlewareFixture($trace);
        $core = $this->makeCore(new Config(), $fixture);
        $core->import([
            new PriorityMiddleware(TraceMiddlewareFixture::class, 10),
            new PriorityMiddleware(TraceMiddlewareFixture::class, 1),
        ]);
        $core->push(static function ($value, $next) use (&$trace) {
            $trace[] = [$value, ['closure']];
            return $next($value);
        }, 5);

        $core->dispatch('start', static fn ($value) => $value);

        $this->assertSame([['start', []], ['start', ['closure']], ['start', []]], $trace);
    }

    public function testCallArgumentsOverrideAliasDefaults(): void
    {
        $trace = [];
        $fixture = new TraceMiddlewareFixture($trace);
        $core = $this->makeCore(new Config(['middleware' => ['alias' => [
            'role' => TraceMiddlewareFixture::class,
            'short' => TraceMiddlewareFixture::class . ':default',
        ]]]), $fixture);
        $core->import(['role:admin', 'short:a,b', TraceMiddlewareFixture::class . ':x']);
        $core->dispatch('start', static fn ($value) => $value);
        $this->assertSame([['start', ['admin']], ['start', ['a', 'b']], ['start', ['x']]], $trace);
    }

    public function testSetReplacesQueueAndMergesGlobalMiddleware(): void
    {
        $trace = [];
        $fixture = new TraceMiddlewareFixture($trace);
        $config = new Config(['middleware' => ['http' => [TraceMiddlewareFixture::class => 1]]]);
        $core = $this->makeCore($config, $fixture, 'http');

        $core->set([TraceMiddlewareFixture::class]);
        $this->assertCount(2, $core->all());

        $core->dispatch('start', static fn ($value) => $value);
        $this->assertCount(2, $trace);
    }

    private function makeCore(Config $config, TraceMiddlewareFixture $fixture, ?string $type = null): CoreMiddleware
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('make')->willReturnCallback(static function (string $abstract) use ($fixture) {
            if ($abstract === PipelineInterface::class) {
                return new Pipeline();
            }
            if ($abstract === TraceMiddlewareFixture::class) {
                return $fixture;
            }
            throw new LogicException("Unexpected middleware class: {$abstract}");
        });

        if ($type !== null) {
            $config->set('middleware.' . $type, [TraceMiddlewareFixture::class => 1]);
        }

        $core = new CoreMiddleware($container, $config);
        if ($type !== null) {
            $global = (array) $config->get('middleware.' . $type, []);
            $core->import($global);
            $property = new ReflectionProperty(CoreMiddleware::class, 'globalMiddleware');
            $property->setValue($core, $global);
        }

        return $core;
    }
}

class TraceMiddlewareFixture
{
    public function __construct(public array &$trace)
    {
    }

    public function process(mixed $request, mixed $next, string ...$args): mixed
    {
        $this->trace[] = [$request, $args];
        return $next($request);
    }
}
