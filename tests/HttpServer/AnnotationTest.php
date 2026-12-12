<?php

declare(strict_types=1);

namespace LarmiasTest\HttpServer;

use Larmias\Contracts\CoreMiddlewareInterface;
use Larmias\HttpServer\Annotation\AutoController;
use Larmias\HttpServer\Annotation\Controller;
use Larmias\HttpServer\Annotation\DeleteMapping;
use Larmias\HttpServer\Annotation\GetMapping;
use Larmias\HttpServer\Annotation\Mapping;
use Larmias\HttpServer\Annotation\Middleware;
use Larmias\HttpServer\Annotation\PatchMapping;
use Larmias\HttpServer\Annotation\PostMapping;
use Larmias\HttpServer\Annotation\PriorityMiddleware;
use Larmias\HttpServer\Annotation\PutMapping;
use Larmias\HttpServer\Annotation\RequestMapping;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionAttribute;
use ReflectionClass;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class AnnotationTest extends TestCase
{
    public function testRequestMappingDefaultsToGetAndPost(): void
    {
        $mapping = new RequestMapping('/users');
        self::assertInstanceOf(Mapping::class, $mapping);
        self::assertSame(['GET', 'POST'], $mapping->methods);
        self::assertSame('/users', $mapping->path);
        self::assertSame([], $mapping->options);
    }

    public function testMappingConstructorsSetHttpMethod(): void
    {
        self::assertSame(['GET'], (new GetMapping('/g'))->methods);
        self::assertSame(['POST'], (new PostMapping('/p'))->methods);
        self::assertSame(['PUT'], (new PutMapping('/u'))->methods);
        self::assertSame(['DELETE'], (new DeleteMapping('/d'))->methods);
        self::assertSame(['PATCH'], (new PatchMapping('/pa'))->methods);
        self::assertSame('/p', (new PostMapping('/p'))->path);
        self::assertSame(['name' => 'x'], (new GetMapping('/g', ['name' => 'x']))->options);
    }

    public function testControllerAndAutoControllerStorePrefixAndMiddleware(): void
    {
        $controller = new Controller('/api', ['auth']);
        self::assertSame('/api', $controller->prefix);
        self::assertSame(['auth'], $controller->middleware);

        $auto = new AutoController('/auto');
        self::assertSame('/auto', $auto->prefix);
        self::assertSame([], $auto->middleware);
    }

    public function testMiddlewareIsRepeatableAndCollectsArgs(): void
    {
        $ref = new ReflectionClass(AnnotatedController::class);
        $attributes = $ref->getAttributes(Middleware::class);
        self::assertCount(2, $attributes);
        /** @var Middleware $first */
        $first = $attributes[0]->newInstance();
        /** @var Middleware $second */
        $second = $attributes[1]->newInstance();
        self::assertSame(['auth', 'throttle'], $first->middleware);
        self::assertSame(['cors'], $second->middleware);
    }

    public function testPriorityMiddlewareDefaults(): void
    {
        $priority = new PriorityMiddleware('auth');
        self::assertSame('auth', $priority->middleware);
        self::assertSame(CoreMiddlewareInterface::DEFAULT_PRIORITY, $priority->priority);

        $priority = new PriorityMiddleware('auth', 99);
        self::assertSame(99, $priority->priority);
    }

    public function testMappingAttributesAreMethodTargets(): void
    {
        $ref = new ReflectionClass(AnnotatedController::class);
        $method = $ref->getMethod('store');
        $attrs = $method->getAttributes();
        self::assertNotEmpty($attrs);
        $names = array_map(fn (ReflectionAttribute $attr) => $attr->getName(), $attrs);
        self::assertContains(PostMapping::class, $names);
        self::assertContains(GetMapping::class, $names);
    }
}

#[Middleware('auth', 'throttle')]
#[Middleware('cors')]
class AnnotatedController
{
    #[PostMapping('/store')]
    #[GetMapping('/list')]
    public function store(): void
    {
    }
}
