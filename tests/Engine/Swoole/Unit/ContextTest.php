<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Swoole\Unit;

use Larmias\Engine\Swoole\Context;
use Larmias\Engine\Swoole\Coroutine;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine\Channel;

/**
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class ContextTest extends TestCase
{
    public function testGetSetHasRememberDestroy(): void
    {
        $result = [];
        \Swoole\Coroutine\run(function () use (&$result) {
            $context = new Context(new Coroutine());

            $result['hasBefore'] = $context->has('key');
            $result['getDefault'] = $context->get('key', 'default');
            $result['set'] = $context->set('key', 'value');
            $result['hasAfter'] = $context->has('key');
            $result['get'] = $context->get('key');
            $result['rememberExisting'] = $context->remember('key', fn () => 'new');
            $result['rememberNew'] = $context->remember('other', fn () => 'computed');
            $context->destroy('key');
            $result['hasAfterDestroy'] = $context->has('key');
            $result['getAfterDestroy'] = $context->get('key');
        });

        self::assertFalse($result['hasBefore']);
        self::assertSame('default', $result['getDefault']);
        self::assertSame('value', $result['set']);
        self::assertTrue($result['hasAfter']);
        self::assertSame('value', $result['get']);
        self::assertSame('value', $result['rememberExisting']);
        self::assertSame('computed', $result['rememberNew']);
        self::assertFalse($result['hasAfterDestroy']);
        self::assertNull($result['getAfterDestroy']);
    }

    public function testContextsAreIsolatedBetweenCoroutines(): void
    {
        $result = [];
        \Swoole\Coroutine\run(function () use (&$result) {
            $context = new Context(new Coroutine());
            $context->set('shared', 'main');

            $channel = new Channel(1);
            go(function () use ($context, $channel) {
                $context->set('shared', 'child');
                $context->set('only-child', 1);
                $channel->push($context->get('shared'));
            });
            $result['childValue'] = $channel->pop();
            $result['mainValue'] = $context->get('shared');
            $result['hasOnlyChild'] = $context->has('only-child');
        });

        self::assertSame('child', $result['childValue']);
        self::assertSame('main', $result['mainValue']);
        self::assertFalse($result['hasOnlyChild']);
    }

    public function testInCoroutineAndInFiber(): void
    {
        $result = [];
        \Swoole\Coroutine\run(function () use (&$result) {
            $context = new Context(new Coroutine());
            $result['inCoroutine'] = $context->inCoroutine();
            $result['inFiber'] = $context->inFiber();
        });
        self::assertTrue($result['inCoroutine']);
        self::assertFalse($result['inFiber']);
    }

    public function testNullValueBehavesAsMissing(): void
    {
        $result = [];
        \Swoole\Coroutine\run(function () use (&$result) {
            $context = new Context(new Coroutine());
            $context->set('nullable', null);
            $result['has'] = $context->has('nullable');
            $result['get'] = $context->get('nullable', 'default');
        });
        // isset 语义下 null 视为不存在，get 返回默认值
        self::assertFalse($result['has']);
        self::assertSame('default', $result['get']);
    }

    public function testNonCoroutineFallbackKeepsValues(): void
    {
        $context = new Context(new Coroutine());

        self::assertFalse($context->inCoroutine());
        self::assertFalse($context->has('key'));
        self::assertSame('value', $context->set('key', 'value'));
        self::assertTrue($context->has('key'));
        self::assertSame('value', $context->get('key'));
        self::assertSame('value', $context->remember('key', fn () => 'other'));

        $context->destroy('key');
        self::assertFalse($context->has('key'));
        self::assertSame('default', $context->get('key', 'default'));
    }
}
