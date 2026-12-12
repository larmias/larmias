<?php

declare(strict_types=1);

namespace LarmiasTest\Collection;

use ArrayIterator;
use CachingIterator;
use InvalidArgumentException;
use JsonException;
use Larmias\Collection\Collection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class CollectionTest extends TestCase
{
    public function testConstructor()
    {
        $collection = new Collection([1, 2, 3]);
        $this->assertEquals([1, 2, 3], $collection->all());

        $collection = new Collection(new Collection([1, 2, 3]));
        $this->assertEquals([1, 2, 3], $collection->all());

        $collection = new Collection((function () {
            yield 'a' => 1;
            yield 'b' => 2;
        })());
        $this->assertEquals(['a' => 1, 'b' => 2], $collection->all());
    }

    public function testMake()
    {
        $collection = Collection::make([1, 2, 3]);
        $this->assertInstanceOf(Collection::class, $collection);
        $this->assertEquals([1, 2, 3], $collection->all());
    }

    public function testAll()
    {
        $items = [1, 2, 3];
        $collection = new Collection($items);
        $this->assertEquals($items, $collection->all());
    }

    public function testAvg()
    {
        $collection = new Collection([1, 2, 3, 4]);
        $this->assertEquals(2.5, $collection->avg());

        $collection = new Collection([
            ['price' => 10],
            ['price' => 20],
            ['price' => 30],
        ]);
        $this->assertEquals(20, $collection->avg('price'));
    }

    public function testAverage()
    {
        $collection = new Collection([1, 2, 3]);
        $this->assertEquals(2, $collection->average());
    }

    public function testMedian()
    {
        $collection = new Collection([1, 2, 3]);
        $this->assertEquals(2, $collection->median());

        $collection = new Collection([1, 2, 3, 4]);
        $this->assertEquals(2.5, $collection->median());
    }

    public function testMode()
    {
        $collection = new Collection([1, 2, 2, 3, 3, 3]);
        $this->assertEquals([3], $collection->mode());
    }

    public function testModeRejectsUnsupportedKeys()
    {
        $this->expectException(InvalidArgumentException::class);

        (new Collection([[1], [1]]))->mode();
    }

    public function testCollapse()
    {
        $collection = new Collection([[1, 2], [3, 4], [5, 6]]);
        $collapsed = $collection->collapse();
        $this->assertEquals([1, 2, 3, 4, 5, 6], $collapsed->all());

        $collection = new Collection([
            (function () {
                yield 1;
                yield 2;
            })(),
            new ArrayIterator([3, 4]),
        ]);
        $this->assertEquals([1, 2, 3, 4], $collection->collapse()->all());
    }

    public function testContains()
    {
        $collection = new Collection([1, 2, 3]);
        $this->assertTrue($collection->contains(2));
        $this->assertFalse($collection->contains(4));

        $collection = new Collection(['name' => 'John', 'age' => 25]);
        $this->assertTrue($collection->contains('John'));

        $collection = new Collection([['name' => 'John'], ['name' => 'Jane']]);
        $this->assertTrue($collection->contains('name', 'John'));
    }

    public function testContainsStrict()
    {
        $collection = new Collection(['1', '2', '3']);
        $this->assertTrue($collection->containsStrict('2'));
        $this->assertFalse($collection->containsStrict(2));
    }

    public function testCount()
    {
        $collection = new Collection([1, 2, 3]);
        $this->assertEquals(3, $collection->count());

        $collection = new Collection([]);
        $this->assertEquals(0, $collection->count());
    }

    public function testDiff()
    {
        $collection = new Collection([1, 2, 3, 4]);
        $diff = $collection->diff([2, 4]);
        $this->assertEquals([1, 3], $diff->values()->all());
    }

    public function testEach()
    {
        $collection = new Collection([1, 2, 3]);
        $result = [];
        $collection->each(function ($item) use (&$result) {
            $result[] = $item * 2;
        });
        $this->assertEquals([2, 4, 6], $result);

        $collection = new Collection([1, 2, 3]);
        $result = [];
        $collection->each(function ($item) use (&$result) {
            $result[] = $item;
            if ($item === 2) {
                return false;
            }
        });
        $this->assertEquals([1, 2], $result);
    }

    public function testEvery()
    {
        $collection = new Collection([1, 2, 3, 4]);
        $this->assertTrue($collection->every(function ($item) {
            return $item > 0;
        }));

        $this->assertFalse($collection->every(function ($item) {
            return $item > 2;
        }));
    }

    public function testExcept()
    {
        $collection = new Collection(['name' => 'John', 'age' => 25, 'city' => 'NY']);
        $result = $collection->except(['age']);
        $this->assertEquals(['name' => 'John', 'city' => 'NY'], $result->all());

        $result = $collection->except('age', 'city');
        $this->assertEquals(['name' => 'John'], $result->all());
    }

    public function testFilter()
    {
        $collection = new Collection([1, 2, 3, 4]);
        $filtered = $collection->filter(function ($item) {
            return $item > 2;
        });
        $this->assertEquals([2 => 3, 3 => 4], $filtered->all());

        $filtered = $collection->filter();
        $this->assertEquals([1, 2, 3, 4], $filtered->values()->all());
    }

    public function testFirst()
    {
        $collection = new Collection([1, 2, 3]);
        $this->assertEquals(1, $collection->first());

        $this->assertEquals(2, $collection->first(function ($item) {
            return $item > 1;
        }));

        $this->assertEquals('default', $collection->first(function ($item) {
            return $item > 5;
        }, 'default'));
    }

    public function testFirstWhere()
    {
        $collection = new Collection([
            ['name' => 'John', 'age' => 25],
            ['name' => 'Jane', 'age' => 30],
            ['name' => 'Bob', 'age' => 25],
        ]);

        $result = $collection->firstWhere('age', 25);
        $this->assertEquals(['name' => 'John', 'age' => 25], $result);

        $result = $collection->firstWhere('age', '>', 25);
        $this->assertEquals(['name' => 'Jane', 'age' => 30], $result);
    }

    public function testFlatten()
    {
        $collection = new Collection([[1, 2], [3, 4], [5, 6]]);
        $flattened = $collection->flatten();
        $this->assertEquals([1, 2, 3, 4, 5, 6], $flattened->all());

        $collection = new Collection([[1, [2, 3]], [4, [5, 6]]]);
        $flattened = $collection->flatten(1);
        $this->assertEquals([1, [2, 3], 4, [5, 6]], $flattened->all());

        $collection = new Collection([
            1,
            (function () {
                yield 2;
                yield [3, 4];
            })(),
        ]);
        $this->assertEquals([1, 2, 3, 4], $collection->flatten()->all());
    }

    public function testFlip()
    {
        $collection = new Collection(['name' => 'John', 'age' => 25]);
        $flipped = $collection->flip();
        $this->assertEquals(['John' => 'name', 25 => 'age'], $flipped->all());
    }

    public function testFlipRejectsUnsupportedValues()
    {
        $this->expectException(InvalidArgumentException::class);

        (new Collection([['name' => 'John']]))->flip();
    }

    public function testForget()
    {
        $collection = new Collection(['name' => 'John', 'age' => 25, 'city' => 'NY']);
        $collection->forget('age');
        $this->assertEquals(['name' => 'John', 'city' => 'NY'], $collection->all());

        $collection->forget(['name', 'city']);
        $this->assertEquals([], $collection->all());
    }

    public function testGet()
    {
        $collection = new Collection(['name' => 'John', 'age' => 25]);
        $this->assertEquals('John', $collection->get('name'));
        $this->assertEquals(25, $collection->get('age'));
        $this->assertEquals('default', $collection->get('city', 'default'));
        $this->assertEquals('callback', $collection->get('city', function () {
            return 'callback';
        }));
    }

    public function testGroupBy()
    {
        $collection = new Collection([
            ['category' => 'A', 'value' => 1],
            ['category' => 'B', 'value' => 2],
            ['category' => 'A', 'value' => 3],
            ['category' => 'B', 'value' => 4],
        ]);

        $grouped = $collection->groupBy('category');
        $this->assertCount(2, $grouped);
        $this->assertArrayHasKey('A', $grouped->all());
        $this->assertArrayHasKey('B', $grouped->all());
        $this->assertCount(2, $grouped['A']);
        $this->assertCount(2, $grouped['B']);
    }

    public function testHas()
    {
        $collection = new Collection(['name' => 'John', 'age' => 25]);
        $this->assertTrue($collection->has('name'));
        $this->assertTrue($collection->has('name', 'age'));
        $this->assertFalse($collection->has('city'));
        $this->assertFalse($collection->has('name', 'city'));
    }

    public function testImplode()
    {
        $collection = new Collection([1, 2, 3]);
        $this->assertEquals('1,2,3', $collection->implode(','));

        $collection = new Collection([
            ['name' => 'John'],
            ['name' => 'Jane'],
            ['name' => 'Bob'],
        ]);
        $this->assertEquals('John,Jane,Bob', $collection->implode('name', ','));
    }

    public function testIntersect()
    {
        $collection = new Collection([1, 2, 3, 4, 5]);
        $intersect = $collection->intersect([2, 4, 6]);
        $this->assertEquals([2, 4], $intersect->values()->all());
    }

    public function testIsEmpty()
    {
        $collection = new Collection([]);
        $this->assertTrue($collection->isEmpty());

        $collection = new Collection([1]);
        $this->assertFalse($collection->isEmpty());
    }

    public function testIsNotEmpty()
    {
        $collection = new Collection([]);
        $this->assertFalse($collection->isNotEmpty());

        $collection = new Collection([1]);
        $this->assertTrue($collection->isNotEmpty());
    }

    public function testKeys()
    {
        $collection = new Collection(['name' => 'John', 'age' => 25]);
        $keys = $collection->keys();
        $this->assertEquals(['name', 'age'], $keys->all());
    }

    public function testLast()
    {
        $collection = new Collection([1, 2, 3]);
        $this->assertEquals(3, $collection->last());

        $this->assertEquals(2, $collection->last(function ($item) {
            return $item < 3;
        }));

        $this->assertEquals('default', $collection->last(function ($item) {
            return $item > 5;
        }, 'default'));
    }

    public function testMap()
    {
        $collection = new Collection([1, 2, 3]);
        $mapped = $collection->map(function ($item) {
            return $item * 2;
        });
        $this->assertEquals([2, 4, 6], $mapped->all());
    }

    public function testMax()
    {
        $collection = new Collection([1, 5, 3, 2, 4]);
        $this->assertEquals(5, $collection->max());

        $collection = new Collection([
            ['price' => 100],
            ['price' => 200],
            ['price' => 150],
        ]);
        $this->assertEquals(200, $collection->max('price'));
    }

    public function testMerge()
    {
        $collection = new Collection(['name' => 'John', 'age' => 25]);
        $merged = $collection->merge(['city' => 'NY', 'age' => 26]);
        $this->assertEquals([
            'name' => 'John',
            'age' => 26,
            'city' => 'NY',
        ], $merged->all());
    }

    public function testMin()
    {
        $collection = new Collection([5, 1, 3, 2, 4]);
        $this->assertEquals(1, $collection->min());

        $collection = new Collection([
            ['price' => 200],
            ['price' => 100],
            ['price' => 150],
        ]);
        $this->assertEquals(100, $collection->min('price'));
    }

    public function testNth()
    {
        $collection = new Collection([1, 2, 3, 4, 5, 6]);
        $nth = $collection->nth(2);
        $this->assertEquals([1, 3, 5], $nth->all());

        $nth = $collection->nth(2, 1);
        $this->assertEquals([2, 4, 6], $nth->all());
    }

    public function testOnly()
    {
        $collection = new Collection(['name' => 'John', 'age' => 25, 'city' => 'NY']);
        $only = $collection->only(['name', 'city']);
        $this->assertEquals(['name' => 'John', 'city' => 'NY'], $only->all());

        $only = $collection->only('name', 'age');
        $this->assertEquals(['name' => 'John', 'age' => 25], $only->all());
    }

    public function testPluck()
    {
        $collection = new Collection([
            ['name' => 'John', 'age' => 25],
            ['name' => 'Jane', 'age' => 30],
            ['name' => 'Bob', 'age' => 35],
        ]);

        $names = $collection->pluck('name');
        $this->assertEquals(['John', 'Jane', 'Bob'], $names->all());

        $withKey = $collection->pluck('age', 'name');
        $this->assertEquals(['John' => 25, 'Jane' => 30, 'Bob' => 35], $withKey->all());
    }

    public function testPop()
    {
        $collection = new Collection([1, 2, 3]);
        $this->assertEquals(3, $collection->pop());
        $this->assertEquals([1, 2], $collection->all());

        $emptyCollection = new Collection([]);
        $this->assertNull($emptyCollection->pop());
    }

    public function testPrepend()
    {
        $collection = new Collection([2, 3]);
        $collection->prepend(1);
        $this->assertEquals([1, 2, 3], $collection->all());

        $collection = new Collection(['b' => 2, 'c' => 3]);
        $collection->prepend(1, 'a');
        $this->assertEquals(['a' => 1, 'b' => 2, 'c' => 3], $collection->all());
    }

    public function testPush()
    {
        $collection = new Collection([1, 2]);
        $collection->push(3);
        $this->assertEquals([1, 2, 3], $collection->all());
    }

    public function testPull()
    {
        $collection = new Collection(['name' => 'John', 'age' => 25]);
        $this->assertEquals('John', $collection->pull('name'));
        $this->assertEquals(['age' => 25], $collection->all());

        $this->assertEquals('default', $collection->pull('city', 'default'));
    }

    public function testPut()
    {
        $collection = new Collection(['name' => 'John']);
        $collection->put('age', 25);
        $this->assertEquals(['name' => 'John', 'age' => 25], $collection->all());

        $collection->put('name', 'Jane');
        $this->assertEquals(['name' => 'Jane', 'age' => 25], $collection->all());
    }

    public function testRandom()
    {
        $collection = new Collection([1, 2, 3, 4, 5]);

        $random = $collection->random();
        $this->assertContains($random, [1, 2, 3, 4, 5]);

        $randomItems = $collection->random(3);
        $this->assertCount(3, $randomItems);
        $this->assertInstanceOf(Collection::class, $randomItems);

        foreach ($randomItems as $item) {
            $this->assertContains($item, [1, 2, 3, 4, 5]);
        }
    }

    public function testReduce()
    {
        $collection = new Collection([1, 2, 3, 4]);
        $sum = $collection->reduce(function ($carry, $item) {
            return $carry + $item;
        }, 0);
        $this->assertEquals(10, $sum);
    }

    public function testReject()
    {
        $collection = new Collection([1, 2, 3, 4]);
        $rejected = $collection->reject(function ($item) {
            return $item > 2;
        });
        $this->assertEquals([1, 2], $rejected->values()->all());

        $rejected = $collection->reject(3);
        $this->assertEquals([1, 2, 4], $rejected->values()->all());
    }

    public function testReverse()
    {
        $collection = new Collection([1, 2, 3]);
        $reversed = $collection->reverse();
        $this->assertEquals([3, 2, 1], $reversed->values()->all());

        $collection = new Collection(['a' => 1, 'b' => 2, 'c' => 3]);
        $reversed = $collection->reverse();
        $this->assertEquals(['c' => 3, 'b' => 2, 'a' => 1], $reversed->all());
    }

    public function testSearch()
    {
        $collection = new Collection([2, 4, 6, 8]);
        $this->assertEquals(1, $collection->search(4));
        $this->assertFalse($collection->search(5));

        $this->assertEquals(2, $collection->search(function ($item) {
            return $item > 5;
        }));
    }

    public function testShift()
    {
        $collection = new Collection([1, 2, 3]);
        $this->assertEquals(1, $collection->shift());
        $this->assertEquals([2, 3], $collection->all());

        $emptyCollection = new Collection([]);
        $this->assertNull($emptyCollection->shift());
    }

    public function testShuffle()
    {
        $collection = new Collection([1, 2, 3, 4, 5]);
        $shuffled = $collection->shuffle();
        $this->assertCount(5, $shuffled);
        $this->assertNotEquals([1, 2, 3, 4, 5], $shuffled->values()->all());

        $sortedOriginal = $collection->sort()->values()->all();
        $sortedShuffled = $shuffled->sort()->values()->all();
        $this->assertEquals($sortedOriginal, $sortedShuffled);
    }

    public function testSlice()
    {
        $collection = new Collection([1, 2, 3, 4, 5]);
        $slice = $collection->slice(2);
        $this->assertEquals([3, 4, 5], $slice->values()->all());

        $slice = $collection->slice(1, 3);
        $this->assertEquals([2, 3, 4], $slice->values()->all());
    }

    public function testSort()
    {
        $collection = new Collection([5, 3, 1, 4, 2]);
        $sorted = $collection->sort();
        $this->assertEquals([1, 2, 3, 4, 5], $sorted->values()->all());

        $sorted = $collection->sort(function ($a, $b) {
            return $b <=> $a;
        });
        $this->assertEquals([5, 4, 3, 2, 1], $sorted->values()->all());
    }

    public function testSortBy()
    {
        $collection = new Collection([
            ['name' => 'John', 'age' => 30],
            ['name' => 'Jane', 'age' => 25],
            ['name' => 'Bob', 'age' => 35],
        ]);

        $sorted = $collection->sortBy('age');
        $this->assertEquals('Jane', $sorted->first()['name']);
        $this->assertEquals('Bob', $sorted->last()['name']);

        $sorted = $collection->sortByDesc('age');
        $this->assertEquals('Bob', $sorted->first()['name']);
        $this->assertEquals('Jane', $sorted->last()['name']);
    }

    public function testSum()
    {
        $collection = new Collection([1, 2, 3, 4]);
        $this->assertEquals(10, $collection->sum());

        $collection = new Collection([
            ['price' => 10, 'quantity' => 1],
            ['price' => 20, 'quantity' => 2],
            ['price' => 30, 'quantity' => 1],
        ]);
        $this->assertEquals(80, $collection->sum(function ($item) {
            return $item['price'] * $item['quantity'];
        }));
    }

    public function testTake()
    {
        $collection = new Collection([1, 2, 3, 4, 5]);
        $taken = $collection->take(3);
        $this->assertEquals([1, 2, 3], $taken->values()->all());

        $taken = $collection->take(-2);
        $this->assertEquals([4, 5], $taken->values()->all());
    }

    public function testTap()
    {
        $collection = new Collection([1, 2, 3]);
        $tapped = [];

        $result = $collection->tap(function ($collection) use (&$tapped) {
            $tapped = $collection->map(function ($item) {
                return $item * 2;
            })->all();
        });

        $this->assertInstanceOf(Collection::class, $result);
        $this->assertEquals([1, 2, 3], $result->all());
        $this->assertEquals([2, 4, 6], $tapped);
    }

    public function testTransform()
    {
        $collection = new Collection([1, 2, 3]);
        $collection->transform(function ($item) {
            return $item * 2;
        });
        $this->assertEquals([2, 4, 6], $collection->all());
    }

    public function testUnique()
    {
        $collection = new Collection([1, 2, 2, 3, 3, 3]);
        $unique = $collection->unique();
        $this->assertEquals([1, 2, 3], $unique->values()->all());

        $collection = new Collection([
            ['name' => 'John', 'age' => 25],
            ['name' => 'Jane', 'age' => 25],
            ['name' => 'Bob', 'age' => 30],
        ]);

        $unique = $collection->unique('age');
        $this->assertCount(2, $unique);
    }

    public function testValues()
    {
        $collection = new Collection(['a' => 1, 'b' => 2, 'c' => 3]);
        $values = $collection->values();
        $this->assertEquals([1, 2, 3], $values->all());
    }

    public function testWhen()
    {
        $collection = new Collection([1, 2, 3]);

        $result = $collection->when(true, function ($collection) {
            return $collection->push(4);
        });
        $this->assertEquals([1, 2, 3, 4], $result->all());

        $result = $collection->when(false, function ($collection) {
            return $collection->push(5);
        }, function ($collection) {
            return $collection->push(6);
        });
        $this->assertEquals([1, 2, 3, 4, 6], $result->all());
    }

    public function testUnless()
    {
        $collection = new Collection([1, 2, 3]);

        $result = $collection->unless(false, function ($collection) {
            return $collection->push(4);
        });
        $this->assertEquals([1, 2, 3, 4], $result->all());

        $result = $collection->unless(true, function ($collection) {
            return $collection->push(5);
        }, function ($collection) {
            return $collection->push(6);
        });
        $this->assertEquals([1, 2, 3, 4, 6], $result->all());
    }

    public function testWhere()
    {
        $collection = new Collection([
            ['name' => 'John', 'age' => 25],
            ['name' => 'Jane', 'age' => 30],
            ['name' => 'Bob', 'age' => 25],
        ]);

        $filtered = $collection->where('age', 25);
        $this->assertCount(2, $filtered);

        $filtered = $collection->where('age', '>', 25);
        $this->assertCount(1, $filtered);

        $filtered = $collection->where('age', '>=', 25);
        $this->assertCount(3, $filtered);
    }

    public function testWhereIn()
    {
        $collection = new Collection([
            ['name' => 'John', 'age' => 25],
            ['name' => 'Jane', 'age' => 30],
            ['name' => 'Bob', 'age' => 35],
        ]);

        $filtered = $collection->whereIn('age', [25, 35]);
        $this->assertCount(2, $filtered);
    }

    public function testWhereNotIn()
    {
        $collection = new Collection([
            ['name' => 'John', 'age' => 25],
            ['name' => 'Jane', 'age' => 30],
            ['name' => 'Bob', 'age' => 35],
        ]);

        $filtered = $collection->whereNotIn('age', [25, 35]);
        $this->assertCount(1, $filtered);
        $this->assertEquals('Jane', $filtered->first()['name']);
    }

    public function testZip()
    {
        $collection = new Collection([1, 2, 3]);
        $zipped = $collection->zip([4, 5, 6]);

        $this->assertEquals([
            [1, 4],
            [2, 5],
            [3, 6],
        ], $zipped->toArray());
    }

    public function testPad()
    {
        $collection = new Collection([1, 2, 3]);
        $padded = $collection->pad(5, 0);
        $this->assertEquals([1, 2, 3, 0, 0], $padded->all());

        $padded = $collection->pad(2, 0);
        $this->assertEquals([1, 2, 3], $padded->all());
    }

    public function testChunk()
    {
        $collection = new Collection([1, 2, 3, 4, 5, 6]);
        $chunks = $collection->chunk(2);

        $this->assertCount(3, $chunks);
        $this->assertEquals([1, 2], $chunks->get(0)->values()->all());
        $this->assertEquals([3, 4], $chunks->get(1)->values()->all());
        $this->assertEquals([5, 6], $chunks->get(2)->values()->all());
    }

    public function testSplit()
    {
        $collection = new Collection([1, 2, 3, 4, 5, 6]);
        $splits = $collection->split(2);

        $this->assertCount(2, $splits);
        $this->assertEquals([1, 2, 3], $splits->get(0)->all());
        $this->assertEquals([4, 5, 6], $splits->get(1)->all());

        $splits = $collection->split(4);
        $this->assertCount(4, $splits);
    }

    public function testForPage()
    {
        $collection = new Collection([1, 2, 3, 4, 5, 6, 7, 8, 9, 10]);

        $page1 = $collection->forPage(1, 3);
        $this->assertEquals([1, 2, 3], $page1->values()->all());

        $page2 = $collection->forPage(2, 3);
        $this->assertEquals([4, 5, 6], $page2->values()->all());

        $page4 = $collection->forPage(4, 3);
        $this->assertEquals([10], $page4->values()->all());
    }

    public function testPartition()
    {
        $collection = new Collection([1, 2, 3, 4, 5, 6]);
        $partition = $collection->partition(function ($item) {
            return $item % 2 === 0;
        });

        $this->assertCount(2, $partition);
        $this->assertEquals([2, 4, 6], $partition->get(0)->values()->all());
        $this->assertEquals([1, 3, 5], $partition->get(1)->values()->all());
    }

    public function testPipe()
    {
        $collection = new Collection([1, 2, 3]);
        $result = $collection->pipe(function ($collection) {
            return $collection->sum();
        });
        $this->assertEquals(6, $result);

        $result = $collection->pipe(function ($collection) {
            return $collection->map(function ($item) {
                return $item * 2;
            })->sum();
        });
        $this->assertEquals(12, $result);
    }

    public function testArrayAccess()
    {
        $collection = new Collection();

        // offsetSet
        $collection['name'] = 'John';
        $collection['age'] = 25;
        $collection[] = 'extra';

        // offsetExists
        $this->assertTrue(isset($collection['name']));
        $this->assertTrue(isset($collection[0]));
        $this->assertFalse(isset($collection['city']));

        // offsetGet
        $this->assertEquals('John', $collection['name']);
        $this->assertEquals(25, $collection['age']);
        $this->assertEquals('extra', $collection[0]);

        // offsetUnset
        unset($collection['age']);
        $this->assertFalse(isset($collection['age']));
    }

    public function testIterator()
    {
        $items = ['a' => 1, 'b' => 2, 'c' => 3];
        $collection = new Collection($items);

        $iterated = [];
        foreach ($collection as $key => $value) {
            $iterated[$key] = $value;
        }

        $this->assertEquals($items, $iterated);
    }

    public function testToArray()
    {
        $collection = new Collection([1, 2, 3]);
        $this->assertEquals([1, 2, 3], $collection->toArray());

        $collection = new Collection(['name' => 'John', 'age' => 25]);
        $this->assertEquals(['name' => 'John', 'age' => 25], $collection->toArray());
    }

    public function testToJson()
    {
        $collection = new Collection(['name' => 'John', 'age' => 25]);
        $json = $collection->toJson();
        $this->assertEquals('{"name":"John","age":25}', $json);

        $json = $collection->toJson(JSON_PRETTY_PRINT);
        $this->assertStringContainsString('"name": "John"', $json);
        $this->assertStringContainsString('"age": 25', $json);
    }

    public function testToJsonThrowsOnEncodeFailure()
    {
        $this->expectException(JsonException::class);

        (new Collection([fopen('php://memory', 'r')]))->toJson();
    }

    public function testJsonSerialize()
    {
        $collection = new Collection(['name' => 'John', 'age' => 25]);
        $serialized = $collection->jsonSerialize();
        $this->assertEquals(['name' => 'John', 'age' => 25], $serialized);
    }

    public function testGetCachingIterator()
    {
        $collection = new Collection([1, 2, 3]);
        $iterator = $collection->getCachingIterator();
        $this->assertInstanceOf(CachingIterator::class, $iterator);
    }

    public function testToBase()
    {
        $collection = new Collection([1, 2, 3]);
        $base = $collection->toBase();
        $this->assertInstanceOf(Collection::class, $base);
        $this->assertEquals([1, 2, 3], $base->all());
    }

    public function testConcat()
    {
        $collection = new Collection([1, 2, 3]);
        $concatenated = $collection->concat([4, 5, 6]);
        $this->assertEquals([1, 2, 3, 4, 5, 6], $concatenated->all());

        $concatenated = $collection->concat(new Collection([7, 8, 9]));
        $this->assertEquals([1, 2, 3, 7, 8, 9], $concatenated->all());
    }

    public function testUnion()
    {
        $collection = new Collection(['a' => 1, 'b' => 2]);
        $union = $collection->union(['b' => 3, 'c' => 4]);
        $this->assertEquals(['a' => 1, 'b' => 2, 'c' => 4], $union->all());
    }

    public function testCombine()
    {
        $collection = new Collection(['name', 'age']);
        $combined = $collection->combine(['John', 25]);
        $this->assertEquals(['name' => 'John', 'age' => 25], $combined->all());
    }

    public function testMapWithKeys()
    {
        $collection = new Collection([
            ['id' => 1, 'name' => 'John'],
            ['id' => 2, 'name' => 'Jane'],
        ]);

        $mapped = $collection->mapWithKeys(function ($item) {
            return [$item['id'] => $item['name']];
        });

        $this->assertEquals([1 => 'John', 2 => 'Jane'], $mapped->all());

        $mapped = $collection->mapWithKeys(function ($item) {
            yield $item['name'] => $item['id'];
        });

        $this->assertEquals(['John' => 1, 'Jane' => 2], $mapped->all());
    }

    public function testMapWithKeysRejectsInvalidReturn()
    {
        $this->expectException(InvalidArgumentException::class);

        (new Collection([1]))->mapWithKeys(fn () => 1);
    }

    public function testMapInto()
    {
        $collection = new Collection(['John', 'Jane', 'Bob']);
        $mapped = $collection->mapInto(stdClass::class);

        $this->assertCount(3, $mapped);
        foreach ($mapped as $item) {
            $this->assertInstanceOf(stdClass::class, $item);
        }
    }

    public function testMapToGroups()
    {
        $collection = new Collection([
            ['category' => 'A', 'value' => 1],
            ['category' => 'B', 'value' => 2],
            ['category' => 'A', 'value' => 3],
            ['category' => 'B', 'value' => 4],
        ]);

        $grouped = $collection->mapToGroups(function ($item) {
            return [$item['category'] => $item['value']];
        });

        $this->assertArrayHasKey('A', $grouped->all());
        $this->assertArrayHasKey('B', $grouped->all());
        $this->assertEquals([1, 3], $grouped['A']->all());
        $this->assertEquals([2, 4], $grouped['B']->all());
    }

    public function testFlatMap()
    {
        $collection = new Collection([
            ['name' => 'John', 'hobbies' => ['reading', 'coding']],
            ['name' => 'Jane', 'hobbies' => ['gaming', 'hiking']],
        ]);

        $flatMapped = $collection->flatMap(function ($item) {
            return $item['hobbies'];
        });

        $this->assertEquals(['reading', 'coding', 'gaming', 'hiking'], $flatMapped->all());

        $flatMapped = (new Collection([1, 3]))->flatMap(function ($item) {
            yield $item;
            yield $item + 1;
        });

        $this->assertEquals([1, 2, 3, 4], $flatMapped->all());
    }

    public function testMapSpread()
    {
        $collection = new Collection([
            [1, 2, 'item1'],
            [3, 4, 'item2'],
        ]);

        $mapped = $collection->mapSpread(function ($a, $b, $c) {
            return $a + $b . '-' . $c;
        });

        $this->assertEquals(['3-item1', '7-item2'], $mapped->all());

        $collection = new Collection([
            (function () {
                yield 1;
                yield 2;
            })(),
        ]);

        $mapped = $collection->mapSpread(fn ($a, $b) => $a + $b);
        $this->assertEquals([3], $mapped->all());
    }

    public function testEachSpread()
    {
        $collection = new Collection([
            ['John', 'Doe'],
            ['Jane', 'Smith'],
        ]);

        $result = [];
        $collection->eachSpread(function ($firstName, $lastName) use (&$result) {
            $result[] = $firstName . ' ' . $lastName;
        });

        $this->assertEquals(['John Doe', 'Jane Smith'], $result);

        $collection = new Collection([
            (function () {
                yield 'John';
                yield 'Doe';
            })(),
        ]);

        $result = [];
        $collection->eachSpread(function ($firstName, $lastName) use (&$result) {
            $result[] = $firstName . ' ' . $lastName;
        });

        $this->assertEquals(['John Doe'], $result);
    }

    public function testWhereInAcceptsGenerator()
    {
        $collection = new Collection([
            ['id' => 1],
            ['id' => 2],
            ['id' => 3],
        ]);

        $filtered = $collection->whereIn('id', (function () {
            yield 1;
            yield 3;
        })());

        $this->assertEquals([['id' => 1], ['id' => 3]], $filtered->values()->all());
    }

    public function testZipAcceptsGenerator()
    {
        $zipped = (new Collection([1, 2]))->zip((function () {
            yield 'a';
            yield 'b';
        })());

        $this->assertEquals([[1, 'a'], [2, 'b']], $zipped->toArray());
    }

    public function testSplitRejectsInvalidGroupCount()
    {
        $this->expectException(InvalidArgumentException::class);

        (new Collection([1, 2, 3]))->split(0);
    }

    public function testNthRejectsInvalidStep()
    {
        $this->expectException(InvalidArgumentException::class);

        (new Collection([1, 2, 3]))->nth(0);
    }

    public function testCombineRejectsMismatchedCounts()
    {
        $this->expectException(InvalidArgumentException::class);

        (new Collection(['name', 'age']))->combine(['Taylor']);
    }

    public function testHasDetectsNullValues(): void
    {
        $collection = new Collection(['name' => null, 'age' => 18]);

        $this->assertTrue($collection->has('name'));
        $this->assertTrue($collection->has('name', 'age'));
        $this->assertTrue($collection->has(['name', 'age']));
        $this->assertFalse($collection->has('missing'));
    }

    public function testContainsStrictCallbackCanMatchNull(): void
    {
        $collection = new Collection([null, false, 0, '']);

        $this->assertTrue($collection->containsStrict(fn ($value) => $value === null));
        $this->assertTrue($collection->containsStrict(fn ($value) => $value === false));
        $this->assertFalse($collection->containsStrict(fn ($value) => $value === 'missing'));
    }

    public function testOffsetGetReturnsNullForMissingKey(): void
    {
        $collection = new Collection(['name' => 'larmias']);

        $this->assertNull($collection['missing']);
        $this->assertSame('larmias', $collection['name']);
    }
}
