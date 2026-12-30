<?php

declare(strict_types=1);

namespace LarmiasTest\Support;

use Larmias\Contracts\Arrayable;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Support\Helper;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class HelperTest extends TestCase
{
    public function testIsMethodsExists(): void
    {
        $object = new HelperFixture();

        $this->assertTrue(Helper::isMethodsExists($object, 'first'));
        $this->assertTrue(Helper::isMethodsExists($object, ['first', 'second']));
        $this->assertFalse(Helper::isMethodsExists($object, 'missing'));
        $this->assertFalse(Helper::isMethodsExists($object, ['first', 'missing']));
    }

    public function testPrepareHandler(): void
    {
        $this->assertSame(['LarmiasTest\Support\HelperFixture', 'first'], Helper::prepareHandler(HelperFixture::class . '@first'));
        $this->assertSame(['LarmiasTest\Support\HelperFixture', 'staticMethod'], Helper::prepareHandler(HelperFixture::class . '::staticMethod'));
        $this->assertSame([HelperFixture::class, '__invoke'], Helper::prepareHandler(HelperFixture::class));
        $this->assertSame([HelperFixture::class, 'first'], Helper::prepareHandler([HelperFixture::class, 'first']));
        $this->assertSame(['not-exists', null], Helper::prepareHandler('not-exists'));
        $this->assertNull(Helper::prepareHandler([]));
        $this->assertSame(['not-exists', null], Helper::prepareHandler('not-exists'));
    }

    public function testBuildKey(): void
    {
        $this->assertSame(Helper::buildKey('a', 1), Helper::buildKey('a', 1));
        $this->assertNotSame(Helper::buildKey('a', 1), Helper::buildKey('a', 2));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', Helper::buildKey('a'));
    }

    public function testUSort(): void
    {
        $list = [
            ['score' => 1],
            ['score' => 3],
            ['score' => 2],
        ];

        $desc = Helper::uSort($list, 'score');
        $this->assertSame([3, 2, 1], array_column($desc, 'score'));
        $this->assertSame([1, 2, 3], array_column(Helper::uSort($list, 'score', 'asc'), 'score'));
        $this->assertSame([1, 3, 2], array_column($list, 'score'));

        $arrayable = new HelperArrayableFixture($list);
        $this->assertSame([3, 2, 1], array_column(Helper::uSort($arrayable, 'score'), 'score'));
    }

    public function testGetStartFile(): void
    {
        $file = Helper::getStartFile();

        $this->assertIsString($file);
        $this->assertNotSame('', $file);
        $this->assertSame($file, Helper::getStartFile());
    }

    public function testIsTrueAsync(): void
    {
        $original = Helper::getCoroutine();

        try {
            $coroutine = $this->createMock(CoroutineInterface::class);
            $coroutine->method('isTrueAsync')->willReturn(true);
            Helper::setCoroutine($coroutine);
            $this->assertTrue(Helper::isTrueAsync());

            $coroutine = $this->createMock(CoroutineInterface::class);
            $coroutine->method('isTrueAsync')->willReturn(false);
            Helper::setCoroutine($coroutine);
            $this->assertFalse(Helper::isTrueAsync());

            Helper::setCoroutine(null);
            $this->assertFalse(Helper::isTrueAsync());
        } finally {
            Helper::setCoroutine($original);
        }
    }
}

class HelperFixture
{
    public function __invoke(): void
    {
    }

    public function first(): void
    {
    }

    public function second(): void
    {
    }

    public static function staticMethod(): void
    {
    }
}

class HelperArrayableFixture implements Arrayable
{
    public function __construct(private array $items)
    {
    }

    public function toArray(): array
    {
        return $this->items;
    }
}
