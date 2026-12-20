<?php

declare(strict_types=1);

namespace LarmiasTest\Context;

use Larmias\Context\ArrayContext;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ArrayContextTest extends TestCase
{
    public function testCrud(): void
    {
        $context = new ArrayContext();

        self::assertFalse($context->has('name'));
        self::assertSame('fallback', $context->get('name', 'fallback'));

        self::assertSame('larmias', $context->set('name', 'larmias'));
        self::assertTrue($context->has('name'));
        self::assertSame('larmias', $context->get('name'));

        self::assertNull($context->set('nullable', null));
        self::assertTrue($context->has('nullable'));
        self::assertNull($context->get('nullable', 'fallback'));

        $context->destroy('name');
        self::assertFalse($context->has('name'));
        self::assertSame('fallback', $context->get('name', 'fallback'));
    }

    public function testRemember(): void
    {
        $context = new ArrayContext();
        $calls = 0;

        $first = $context->remember('cached', static function () use (&$calls): string {
            ++$calls;

            return 'first';
        });
        $second = $context->remember('cached', static function () use (&$calls): string {
            ++$calls;

            return 'second';
        });

        self::assertSame('first', $first);
        self::assertSame('first', $second);
        self::assertSame(1, $calls);
    }

    public function testCoroutineAndFiberFlags(): void
    {
        $context = new ArrayContext();

        self::assertFalse($context->inCoroutine());
        self::assertFalse($context->inFiber());
    }
}
