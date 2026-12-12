<?php

declare(strict_types=1);

namespace LarmiasTest\Collection;

use Generator;
use InvalidArgumentException;
use Larmias\Collection\Collection;
use Larmias\Collection\LazyCollection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function Larmias\Collection\lazy_collect;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class LazyCollectionTest extends TestCase
{
    public function testMakeFromGeneratorFactoryIsLazyAndReIterable(): void
    {
        $created = 0;
        $yielded = 0;

        $collection = LazyCollection::make(function () use (&$created, &$yielded): Generator {
            ++$created;
            for ($i = 1; $i <= 3; ++$i) {
                ++$yielded;
                yield $i;
            }
        });

        $mapped = $collection->map(fn ($value) => $value * 2);

        $this->assertSame(0, $created);
        $this->assertSame(0, $yielded);
        $this->assertSame([2, 4, 6], $mapped->all());
        $this->assertSame([2, 4, 6], $mapped->all());
        $this->assertSame(2, $created);
        $this->assertSame(6, $yielded);
    }

    public function testDirectGeneratorIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new LazyCollection((function () {
            yield 1;
        })());
    }

    public function testTakeDoesNotConsumeTheWholeGenerator(): void
    {
        $yielded = 0;

        $collection = LazyCollection::make(function () use (&$yielded): Generator {
            for ($i = 1; $i <= 100; ++$i) {
                ++$yielded;
                yield $i;
            }
        })->take(3);

        $this->assertSame([1, 2, 3], $collection->all());
        $this->assertSame(4, $yielded);
    }

    public function testCommonLazyOperations(): void
    {
        $collection = LazyCollection::make(function () {
            yield ['id' => 1, 'name' => 'Taylor'];
            yield ['id' => 2, 'name' => 'Abigail'];
            yield ['id' => 3, 'name' => 'Jess'];
        });

        $result = $collection
            ->where('id', '>', 1)
            ->pluck('name')
            ->values()
            ->all();

        $this->assertSame(['Abigail', 'Jess'], $result);
    }

    public function testFlatMapCollapseChunkAndConcat(): void
    {
        $collection = LazyCollection::make(function () {
            yield 1;
            yield 3;
        });

        $this->assertSame([1, 2, 3, 4, 5], $collection
            ->flatMap(function ($value) {
                yield $value;
                yield $value + 1;
            })
            ->concat([5])
            ->all());

        $chunks = LazyCollection::make(fn () => yield from [1, 2, 3])
            ->chunk(2)
            ->map(fn (Collection $chunk) => $chunk->values()->all())
            ->all();

        $this->assertSame([[1, 2], [3]], $chunks);
    }

    public function testTerminalMethods(): void
    {
        $collection = lazy_collect(fn () => yield from [1, 2, 3, 4]);

        $this->assertSame(4, $collection->count());
        $this->assertSame(10, $collection->sum());
        $this->assertSame(2, $collection->first(fn ($value) => $value > 1));
        $this->assertSame([2, 4], $collection->nth(2, 1)->values()->all());
        $this->assertSame('[1,2,3,4]', $collection->toJson());
    }

    public function testInvalidSourceFactoryReturnIsRejectedWhenIterated(): void
    {
        $this->expectException(InvalidArgumentException::class);

        LazyCollection::make(fn () => 1)->all();
    }
}
