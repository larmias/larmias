<?php

declare(strict_types=1);

namespace LarmiasTest\Support\Traits;

use Larmias\Support\Traits\HasEvents;
use LarmiasTest\Support\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class HasEventsTest extends TestCase
{
    public function testOnSingleEvent(): void
    {
        $target = new HasEventsFixture();

        $this->assertSame($target, $target->on('start', static fn () => 'started'));
        $this->assertTrue($target->hasListen('start'));
        $this->assertFalse($target->hasListen('missing'));
        $this->assertSame('started', $target->fireEvent('start'));
        $this->assertFalse($target->fireEvent('missing'));
    }

    public function testOnMultipleEvents(): void
    {
        $target = new HasEventsFixture();
        $handler = static fn (string $prefix, string $value) => $prefix . ':' . $value;

        $target->on('one,two', $handler);
        $target->on(['three', 'four'], $handler);

        foreach (['one', 'two', 'three', 'four'] as $name) {
            $this->assertTrue($target->hasListen($name));
            $this->assertSame('event:' . $name, $target->fireEvent($name, 'event', $name));
        }
    }

    public function testCallbackIsReplacedAndCanReturnAnyValue(): void
    {
        $target = new HasEventsFixture();
        $target->on('value', static fn () => 1);
        $this->assertSame(1, $target->fireEvent('value'));

        $target->on('value', static fn () => ['a', 'b']);
        $this->assertSame(['a', 'b'], $target->fireEvent('value'));
    }
}

class HasEventsFixture
{
    use HasEvents;
}
