<?php

declare(strict_types=1);

namespace LarmiasTest\HttpCsrf;

use Closure;
use Larmias\Context\ApplicationContext;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\SessionInterface;
use Larmias\Http\CSRF\Contracts\CsrfManagerInterface;
use Larmias\Http\CSRF\CsrfManager;
use Larmias\Http\CSRF\Exceptions\TokenMismatchException;
use Larmias\Http\CSRF\Middleware\CsrfMiddleware;
use Larmias\Http\Message\Response;
use Larmias\Http\Message\ServerRequest;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;

use function Larmias\Http\CSRF\csrf_field;
use function Larmias\Http\CSRF\csrf_token;
use function Larmias\Http\CSRF\csrf_token_name;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class CsrfTest extends TestCase
{
    public function testManagerGeneratesAndKeepsToken(): void
    {
        $session = $this->makeSession();
        $manager = new CsrfManager($session);

        $manager->init();
        $token = $manager->getToken();
        $this->assertSame('generated-id', $token);

        $manager->init();
        $this->assertSame($token, $manager->getToken());

        $manager->regenerateToken();
        $this->assertSame('generated-id', $manager->getToken());
        $this->assertSame('__token', $manager->getTokenName());

        $manager->setTokenName('_csrf');
        $this->assertSame('_csrf', $manager->getTokenName());
    }

    public function testHelperFunctionsInitializeToken(): void
    {
        $previous = ApplicationContext::getContainer();
        $manager = new CsrfManager($this->makeSession());
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with(CsrfManagerInterface::class)->willReturn($manager);
        ApplicationContext::setContainer($container);

        try {
            $this->assertSame('generated-id', csrf_token());
            $this->assertSame('__token', csrf_token_name());
            $this->assertSame('<input type="hidden" name="__token" value="generated-id"/>', csrf_field());
        } finally {
            ApplicationContext::setContainer($previous);
        }
    }

    public function testMiddlewareAllowsReadRequests(): void
    {
        [$middleware, $manager] = $this->makeMiddleware();
        $manager->init();
        $request = new ServerRequest('GET', '/');
        $response = new Response();

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->once())->method('handle')->willReturn($response);

        $result = $middleware->process($request, $handler);
        $this->assertInstanceOf(ResponseInterface::class, $result);
        $this->assertNotEmpty($result->getHeaderLine('Set-Cookie'));
    }

    public function testMiddlewareRejectsPostWithoutToken(): void
    {
        [$middleware, $manager] = $this->makeMiddleware();
        $manager->init();
        $request = new ServerRequest('POST', '/');

        $this->expectException(TokenMismatchException::class);
        $middleware->process($request, $this->createMock(RequestHandlerInterface::class));
    }

    public function testMiddlewareAcceptsPostWithMatchingToken(): void
    {
        [$middleware, $manager] = $this->makeMiddleware();
        $manager->init();
        $request = (new ServerRequest('POST', '/'))->withParsedBody(['__token' => $manager->getToken()]);
        $response = new Response();

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($response);

        $this->assertInstanceOf(ResponseInterface::class, $middleware->process($request, $handler));
    }

    private function makeSession(): SessionInterface
    {
        $session = $this->createMock(SessionInterface::class);
        $session->method('generateSessionId')->willReturn('generated-id');
        $session->method('has')->willReturn(false);
        $session->method('get')->willReturn('generated-id');
        return $session;
    }

    /**
     * @return array{0: CsrfMiddleware, 1: CsrfManager}
     */
    private function makeMiddleware(): array
    {
        $manager = new CsrfManager($this->makeSession());
        $container = $this->createMock(ContainerInterface::class);
        $container->method('make')->willReturn($manager);
        $config = $this->createMock(ConfigInterface::class);
        $config->method('get')->willReturn('');

        return [new CsrfMiddleware($container, new ArrayCsrfContext($manager), $config), $manager];
    }
}

class ArrayCsrfContext implements ContextInterface
{
    public array $items = [];

    public function __construct(private CsrfManagerInterface $manager)
    {
    }

    public function get(string $id, mixed $default = null, ?int $cid = null): mixed
    {
        return $this->items[$id] ?? $default;
    }

    public function set(string $id, mixed $value, ?int $cid = null): mixed
    {
        return $this->items[$id] = $value;
    }

    public function remember(string $id, Closure $closure, ?int $cid = null): mixed
    {
        return $this->items[$id] ??= $closure();
    }

    public function has(string $id, ?int $cid = null): bool
    {
        return isset($this->items[$id]);
    }

    public function destroy(string $id, ?int $cid = null): void
    {
        unset($this->items[$id]);
    }

    public function inCoroutine(): bool
    {
        return false;
    }

    public function inFiber(): bool
    {
        return false;
    }
}
