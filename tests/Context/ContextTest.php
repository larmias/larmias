<?php

declare(strict_types=1);

namespace LarmiasTest\Context;

use Closure;
use Larmias\Context\ApplicationContext;
use Larmias\Context\Context;
use Larmias\Context\RequestContext;
use Larmias\Context\ResponseContext;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionProperty;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ContextTest extends TestCase
{
    private ReflectionProperty $contextProperty;

    protected function setUp(): void
    {
        $this->contextProperty = new ReflectionProperty(Context::class, 'context');
    }

    public function testContextCrud(): void
    {
        $context = $this->useContext();

        $this->assertFalse(Context::has('name'));
        $this->assertSame('fallback', Context::get('name', 'fallback'));
        $this->assertSame('larmias', Context::set('name', 'larmias'));
        $this->assertTrue(Context::has('name'));
        $this->assertSame('larmias', Context::get('name'));

        $this->assertSame('cached', Context::remember('cached', static fn () => 'cached'));
        $this->assertSame('cached', Context::remember('cached', static fn () => 'other'));

        Context::destroy('name');
        $this->assertFalse(Context::has('name'));
        $this->assertSame($context, Context::getContext());
    }

    public function testContextUsesCoroutineId(): void
    {
        $this->useContext();

        Context::set('name', 'main', 1);
        Context::set('name', 'child', 2);

        $this->assertSame('main', Context::get('name', null, 1));
        $this->assertSame('child', Context::get('name', null, 2));
        $this->assertSame('fallback', Context::get('name', 'fallback', 3));
    }

    public function testCoroutineFlags(): void
    {
        $context = $this->useContext();
        $context->coroutine = true;
        $context->fiber = true;

        $this->assertTrue(Context::inCoroutine());
        $this->assertTrue(Context::inFiber());
    }

    public function testMissingContextThrows(): void
    {
        $original = $this->contextProperty->getValue();
        $this->contextProperty->setValue(null, null);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('not support: Context');
            Context::get('name');
        } finally {
            $this->contextProperty->setValue(null, $original);
        }
    }

    public function testRequestAndResponseContext(): void
    {
        $this->useContext();
        $request = $this->createMock(ServerRequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);

        $this->assertFalse(RequestContext::has());
        $this->assertSame($request, RequestContext::set($request));
        $this->assertTrue(RequestContext::has());
        $this->assertSame($request, RequestContext::get());

        $this->assertFalse(ResponseContext::has());
        $this->assertSame($response, ResponseContext::set($response));
        $this->assertTrue(ResponseContext::has());
        $this->assertSame($response, ResponseContext::get());
    }

    public function testApplicationContext(): void
    {
        $original = ApplicationContext::getContainer();
        $container = $this->createMock(ContainerInterface::class);

        try {
            $this->assertSame($container, ApplicationContext::setContainer($container));
            $this->assertTrue(ApplicationContext::hasContainer());
            $this->assertSame($container, ApplicationContext::getContainer());
        } finally {
            ApplicationContext::setContainer($original);
        }
    }

    private function useContext(): FakeContext
    {
        $context = new FakeContext();
        Context::setContext($context);
        return $context;
    }
}

class FakeContext implements ContextInterface
{
    public array $data = [];

    public bool $coroutine = false;

    public bool $fiber = false;

    public function get(string $id, mixed $default = null, ?int $cid = null): mixed
    {
        return $this->data[$this->key($id, $cid)] ?? $default;
    }

    public function set(string $id, mixed $value, ?int $cid = null): mixed
    {
        $this->data[$this->key($id, $cid)] = $value;
        return $value;
    }

    public function remember(string $id, Closure $closure, ?int $cid = null): mixed
    {
        if (! isset($this->data[$this->key($id, $cid)])) {
            $this->data[$this->key($id, $cid)] = $closure();
        }
        return $this->data[$this->key($id, $cid)];
    }

    public function has(string $id, ?int $cid = null): bool
    {
        return isset($this->data[$this->key($id, $cid)]);
    }

    public function destroy(string $id, ?int $cid = null): void
    {
        unset($this->data[$this->key($id, $cid)]);
    }

    public function inCoroutine(): bool
    {
        return $this->coroutine;
    }

    public function inFiber(): bool
    {
        return $this->fiber;
    }

    private function key(string $id, ?int $cid): string
    {
        return $cid === null ? $id : $cid . ':' . $id;
    }
}
