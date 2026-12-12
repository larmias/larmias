<?php

declare(strict_types=1);

namespace LarmiasTest\Collection;

use ArrayIterator;
use ArrayObject;
use InvalidArgumentException;
use Larmias\Collection\Arr;
use Larmias\Collection\Collection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ArrTest extends TestCase
{
    public function testAccessible()
    {
        // 测试数组
        $this->assertTrue(Arr::accessible([]));
        $this->assertTrue(Arr::accessible([1, 2, 3]));

        // 测试 ArrayAccess 对象
        $arrayAccess = new ArrayObject([1, 2, 3]);
        $this->assertTrue(Arr::accessible($arrayAccess));

        // 测试非数组/ArrayAccess 对象
        $this->assertFalse(Arr::accessible('string'));
        $this->assertFalse(Arr::accessible(123));
        $this->assertFalse(Arr::accessible(null));
    }

    public function testAdd()
    {
        // 键不存在时添加
        $array = ['name' => 'Taylor'];
        $result = Arr::add($array, 'email', 'taylor@example.com');
        $this->assertEquals([
            'name' => 'Taylor',
            'email' => 'taylor@example.com',
        ], $result);

        // 键存在时不改变
        $array = ['name' => 'Taylor', 'email' => 'original@example.com'];
        $result = Arr::add($array, 'email', 'new@example.com');
        $this->assertEquals([
            'name' => 'Taylor',
            'email' => 'original@example.com',
        ], $result);
    }

    public function testCollapse()
    {
        $array = [[1, 2], [3, 4], [5, 6]];
        $result = Arr::collapse($array);
        $this->assertEquals([1, 2, 3, 4, 5, 6], $result);

        // 包含 Collection 对象
        $collection = new Collection([7, 8]);
        $array = [[1, 2], $collection];
        $result = Arr::collapse($array);
        $this->assertEquals([1, 2, 7, 8], $result);

        // 包含非数组元素
        $array = [[1, 2], 'not-array', [3, 4]];
        $result = Arr::collapse($array);
        $this->assertEquals([1, 2, 3, 4], $result);

        $array = [
            (function () {
                yield 1;
                yield 2;
            })(),
            new ArrayIterator([3, 4]),
        ];
        $result = Arr::collapse($array);
        $this->assertEquals([1, 2, 3, 4], $result);
    }

    public function testCrossJoin()
    {
        $result = Arr::crossJoin([1, 2], ['a', 'b']);
        $expected = [
            [0 => 1, 1 => 'a'],
            [0 => 1, 1 => 'b'],
            [0 => 2, 1 => 'a'],
            [0 => 2, 1 => 'b'],
        ];
        $this->assertEquals($expected, $result);

        // 三个数组的笛卡尔积
        $result = Arr::crossJoin([1], ['a', 'b'], ['x', 'y']);
        $expected = [
            [0 => 1, 1 => 'a', 2 => 'x'],
            [0 => 1, 1 => 'a', 2 => 'y'],
            [0 => 1, 1 => 'b', 2 => 'x'],
            [0 => 1, 1 => 'b', 2 => 'y'],
        ];
        $this->assertEquals($expected, $result);
    }

    public function testDivide()
    {
        $array = ['name' => 'Taylor', 'age' => 25];
        [$keys, $values] = Arr::divide($array);
        $this->assertEquals(['name', 'age'], $keys);
        $this->assertEquals(['Taylor', 25], $values);
    }

    public function testDot()
    {
        $array = [
            'name' => 'Taylor',
            'meta' => [
                'age' => 25,
                'hobby' => [
                    'name' => 'coding',
                ],
            ],
        ];

        $result = Arr::dot($array);
        $expected = [
            'name' => 'Taylor',
            'meta.age' => 25,
            'meta.hobby.name' => 'coding',
        ];
        $this->assertEquals($expected, $result);

        // 带前缀的测试
        $result = Arr::dot($array, 'user.');
        $expected = [
            'user.name' => 'Taylor',
            'user.meta.age' => 25,
            'user.meta.hobby.name' => 'coding',
        ];
        $this->assertEquals($expected, $result);
    }

    public function testExcept()
    {
        $array = ['name' => 'Taylor', 'age' => 25, 'email' => 'taylor@example.com'];

        // 单个键排除
        $result = Arr::except($array, ['age']);
        $this->assertEquals(['name' => 'Taylor', 'email' => 'taylor@example.com'], $result);

        // 多个键排除
        $result = Arr::except($array, ['age', 'email']);
        $this->assertEquals(['name' => 'Taylor'], $result);

        // 字符串键排除
        $result = Arr::except($array, 'age');
        $this->assertEquals(['name' => 'Taylor', 'email' => 'taylor@example.com'], $result);
    }

    public function testExists()
    {
        $array = ['name' => 'Taylor', 'age' => null];

        // 存在的键
        $this->assertTrue(Arr::exists($array, 'name'));

        // 值为 null 的键也存在
        $this->assertTrue(Arr::exists($array, 'age'));

        // 不存在的键
        $this->assertFalse(Arr::exists($array, 'email'));

        // ArrayAccess 对象
        $arrayAccess = new ArrayObject(['name' => 'Taylor']);
        $this->assertTrue(Arr::exists($arrayAccess, 'name'));
    }

    public function testFirst()
    {
        $array = [1, 2, 3, 4];

        // 无回调函数
        $this->assertEquals(1, Arr::first($array));

        // 有回调函数
        $result = Arr::first($array, function ($value) {
            return $value > 2;
        });
        $this->assertEquals(3, $result);

        // 没有匹配项，返回默认值
        $result = Arr::first($array, function ($value) {
            return $value > 10;
        }, 'default');
        $this->assertEquals('default', $result);

        // 空数组，返回默认值
        $result = Arr::first([], null, 'default');
        $this->assertEquals('default', $result);
    }

    public function testLast()
    {
        $array = [1, 2, 3, 4];

        // 无回调函数
        $this->assertEquals(4, Arr::last($array));

        // 有回调函数
        $result = Arr::last($array, function ($value) {
            return $value < 4;
        });
        $this->assertEquals(3, $result);

        // 没有匹配项，返回默认值
        $result = Arr::last($array, function ($value) {
            return $value > 10;
        }, 'default');
        $this->assertEquals('default', $result);
    }

    public function testFlatten()
    {
        $array = [1, [2, 3], [4, [5, 6]]];

        // 无限深度
        $result = Arr::flatten($array);
        $this->assertEquals([1, 2, 3, 4, 5, 6], array_values($result));

        // 深度为 1
        $result = Arr::flatten($array, 1);
        $this->assertEquals([1, 2, 3, 4, [5, 6]], array_values($result));

        // 深度为 2
        $result = Arr::flatten($array, 2);
        $this->assertEquals([1, 2, 3, 4, 5, 6], array_values($result));

        // 包含 Collection 对象
        $collection = new Collection([7, 8]);
        $array = [1, [2, $collection]];
        $result = Arr::flatten($array);
        $this->assertEquals([1, 2, 7, 8], array_values($result));

        $array = [
            1,
            (function () {
                yield 2;
                yield [3, 4];
            })(),
        ];
        $result = Arr::flatten($array);
        $this->assertEquals([1, 2, 3, 4], array_values($result));
    }

    public function testForget()
    {
        $array = ['products' => ['desk' => ['price' => 100]]];

        // 单个键删除
        Arr::forget($array, 'products.desk');
        $this->assertEquals(['products' => []], $array);

        // 多个键删除
        $array = ['name' => 'Taylor', 'age' => 25, 'email' => 'taylor@example.com'];
        Arr::forget($array, ['name', 'age']);
        $this->assertEquals(['email' => 'taylor@example.com'], $array);

        // 点符号删除
        $array = ['user' => ['name' => 'Taylor', 'email' => 'taylor@example.com']];
        Arr::forget($array, 'user.name');
        $this->assertEquals(['user' => ['email' => 'taylor@example.com']], $array);
    }

    public function testGet()
    {
        $array = [
            'name' => 'Taylor',
            'meta' => [
                'age' => 25,
                'address' => [
                    'city' => 'Beijing',
                ],
            ],
        ];

        // 直接键获取
        $this->assertEquals('Taylor', Arr::get($array, 'name'));

        // 点符号获取
        $this->assertEquals(25, Arr::get($array, 'meta.age'));

        // 深层点符号获取
        $this->assertEquals('Beijing', Arr::get($array, 'meta.address.city'));

        // 不存在的键返回默认值
        $this->assertEquals('default', Arr::get($array, 'email', 'default'));

        // 深层不存在的键返回默认值
        $this->assertEquals('default', Arr::get($array, 'meta.email', 'default'));

        // null 键返回整个数组
        $this->assertEquals($array, Arr::get($array, null));
    }

    public function testHas()
    {
        $array = [
            'name' => 'Taylor',
            'meta' => [
                'age' => 25,
            ],
        ];

        // 单个键存在
        $this->assertTrue(Arr::has($array, 'name'));

        // 点符号键存在
        $this->assertTrue(Arr::has($array, 'meta.age'));

        // 键不存在
        $this->assertFalse(Arr::has($array, 'email'));

        // 深层键不存在
        $this->assertFalse(Arr::has($array, 'meta.email'));

        // 多个键都存在
        $this->assertTrue(Arr::has($array, ['name', 'meta.age']));

        // 多个键中有一个不存在
        $this->assertFalse(Arr::has($array, ['name', 'email']));
    }

    public function testIsAssoc()
    {
        // 关联数组
        $this->assertTrue(Arr::isAssoc(['name' => 'Taylor', 'age' => 25]));

        // 非连续数字键的数组
        $this->assertTrue(Arr::isAssoc([1 => 'a', 3 => 'b']));

        // 索引数组
        $this->assertFalse(Arr::isAssoc(['a', 'b', 'c']));

        // 空数组
        $this->assertFalse(Arr::isAssoc([]));

        // 连续数字键数组
        $this->assertFalse(Arr::isAssoc([0 => 'a', 1 => 'b', 2 => 'c']));
    }

    public function testIsList()
    {
        // 索引数组
        $this->assertTrue(Arr::isList(['a', 'b', 'c']));

        // 空数组
        $this->assertTrue(Arr::isList([]));

        // 连续数字键数组
        $this->assertTrue(Arr::isList([0 => 'a', 1 => 'b', 2 => 'c']));

        // 关联数组
        $this->assertFalse(Arr::isList(['name' => 'Taylor', 'age' => 25]));

        // 非连续数字键的数组
        $this->assertFalse(Arr::isList([1 => 'a', 3 => 'b']));
    }

    public function testOnly()
    {
        $array = ['name' => 'Taylor', 'age' => 25, 'email' => 'taylor@example.com'];

        // 获取单个键
        $result = Arr::only($array, ['name']);
        $this->assertEquals(['name' => 'Taylor'], $result);

        // 获取多个键
        $result = Arr::only($array, ['name', 'email']);
        $this->assertEquals([
            'name' => 'Taylor',
            'email' => 'taylor@example.com',
        ], $result);

        // 获取不存在的键
        $result = Arr::only($array, ['name', 'salary']);
        $this->assertEquals(['name' => 'Taylor'], $result);

        // 字符串键
        $result = Arr::only($array, 'name');
        $this->assertEquals(['name' => 'Taylor'], $result);
    }

    public function testPluck()
    {
        $array = [
            ['name' => 'Taylor', 'email' => 'taylor@example.com'],
            ['name' => 'Abigail', 'email' => 'abigail@example.com'],
        ];

        // 只提取值
        $result = Arr::pluck($array, 'name');
        $this->assertEquals(['Taylor', 'Abigail'], $result);

        // 使用键值对提取
        $result = Arr::pluck($array, 'email', 'name');
        $this->assertEquals([
            'Taylor' => 'taylor@example.com',
            'Abigail' => 'abigail@example.com',
        ], $result);

        // 嵌套值提取
        $array = [
            ['user' => ['name' => 'Taylor']],
            ['user' => ['name' => 'Abigail']],
        ];
        $result = Arr::pluck($array, 'user.name');
        $this->assertEquals(['Taylor', 'Abigail'], $result);
    }

    public function testPrepend()
    {
        $array = ['one', 'two', 'three'];

        // 无键添加
        $result = Arr::prepend($array, 'zero');
        $this->assertEquals(['zero', 'one', 'two', 'three'], $result);

        // 有键添加
        $result = Arr::prepend($array, 'zero', 'first');
        $this->assertEquals(['first' => 'zero', 0 => 'one', 1 => 'two', 2 => 'three'], $result);
    }

    public function testPull()
    {
        $array = ['name' => 'Taylor', 'age' => 25];

        // 获取并删除键
        $value = Arr::pull($array, 'name');
        $this->assertEquals('Taylor', $value);
        $this->assertEquals(['age' => 25], $array);

        // 获取不存在的键，默认值
        $array = ['name' => 'Taylor', 'age' => 25];
        $value = Arr::pull($array, 'email', 'default');
        $this->assertEquals('default', $value);
        $this->assertEquals(['name' => 'Taylor', 'age' => 25], $array);
    }

    public function testRandom()
    {
        $array = [1, 2, 3, 4, 5];

        // 获取单个随机值
        $value = Arr::random($array);
        $this->assertContains($value, $array);

        // 获取多个随机值
        $result = Arr::random($array, 3);
        $this->assertCount(3, $result);
        foreach ($result as $item) {
            $this->assertContains($item, $array);
        }

        // 获取0个元素
        $result = Arr::random($array, 0);
        $this->assertEquals([], $result);

        // 请求超过数组长度的元素数，抛出异常
        $this->expectException(InvalidArgumentException::class);
        Arr::random($array, 10);
    }

    public function testRandomRejectsNegativeCount()
    {
        $this->expectException(InvalidArgumentException::class);

        Arr::random([1, 2, 3], -1);
    }

    public function testSet()
    {
        $array = ['user' => ['name' => 'Taylor']];

        // 设置深层键
        Arr::set($array, 'user.email', 'taylor@example.com');
        $this->assertEquals([
            'user' => [
                'name' => 'Taylor',
                'email' => 'taylor@example.com',
            ],
        ], $array);

        // 设置多层键
        Arr::set($array, 'user.profile.age', 25);
        $this->assertEquals([
            'user' => [
                'name' => 'Taylor',
                'email' => 'taylor@example.com',
                'profile' => [
                    'age' => 25,
                ],
            ],
        ], $array);

        // 替换整个数组
        $array = ['old' => 'value'];
        $result = Arr::set($array, null, ['new' => 'value']);
        $this->assertEquals(['new' => 'value'], $result);
    }

    public function testShuffle()
    {
        $array = [1, 2, 3, 4, 5];

        // 随机打乱数组
        $shuffled = Arr::shuffle($array);
        $this->assertCount(5, $shuffled);
        $this->assertEqualsCanonicalizing($array, $shuffled);

        // 使用种子
        $shuffled1 = Arr::shuffle([1, 2, 3, 4, 5], 123);
        $shuffled2 = Arr::shuffle([1, 2, 3, 4, 5], 123);
        $this->assertEquals($shuffled1, $shuffled2);
    }

    public function testSort()
    {
        $array = [3, 1, 4, 2, 5];

        // 默认排序
        $result = Arr::sort($array);
        $this->assertEquals([1, 2, 3, 4, 5], array_values($result));

        // 自定义回调排序
        $array = ['abigail', 'taylor'];
        $result = Arr::sort($array, function ($a, $b) {
            return strlen($a) - strlen($b);
        });
        $this->assertEquals(['taylor', 'abigail'], array_values($result));
    }

    public function testSortRecursive()
    {
        $array = [
            'person' => [
                'name' => 'Taylor',
                'age' => 25,
            ],
            'hobbies' => ['b', 'a'],
        ];

        $result = Arr::sortRecursive($array);
        $this->assertEquals([
            'hobbies' => ['a', 'b'],
            'person' => [
                'age' => 25,
                'name' => 'Taylor',
            ],
        ], $result);
    }

    public function testQuery()
    {
        $array = ['name' => 'Taylor', 'age' => 25];
        $result = Arr::query($array);
        $this->assertEquals('name=Taylor&age=25', $result);

        // 包含特殊字符
        $array = ['name' => 'Taylor & Jones', 'age' => 25];
        $result = Arr::query($array);
        $this->assertEquals('name=Taylor%20%26%20Jones&age=25', $result);
    }

    public function testWhere()
    {
        $array = [1, 2, 3, 4, 5];

        // 过滤偶数
        $result = Arr::where($array, function ($value) {
            return $value % 2 === 0;
        });
        $this->assertEquals([1 => 2, 3 => 4], $result);

        // 使用键值对回调
        $array = [
            'a' => 1,
            'b' => 2,
            'c' => 3,
        ];
        $result = Arr::where($array, function ($value, $key) {
            return $value > 1 && $key !== 'c';
        });
        $this->assertEquals(['b' => 2], $result);
    }

    public function testWrap()
    {
        // 数组保持不变
        $this->assertEquals([1, 2, 3], Arr::wrap([1, 2, 3]));

        // 非数组包装成数组
        $this->assertEquals(['string'], Arr::wrap('string'));
        $this->assertEquals([123], Arr::wrap(123));

        // null 值转换为空数组
        $this->assertEquals([], Arr::wrap(null));
    }

    public function testIsTwoDimension()
    {
        // 二维数组
        $this->assertTrue(Arr::isTwoDimension([[1, 2], [3, 4]]));

        // 三维数组
        $this->assertTrue(Arr::isTwoDimension([[[1, 2]], [[3, 4]]]));

        // 一维数组
        $this->assertFalse(Arr::isTwoDimension([1, 2, 3]));

        // 包含数组的一维数组
        $this->assertTrue(Arr::isTwoDimension([1, [2, 3], 4]));

        // 空数组
        $this->assertFalse(Arr::isTwoDimension([]));
    }

    public function testGetWithIntegerKeys(): void
    {
        $this->assertSame('b', Arr::get(['a', 'b', 'c'], 1));
        $this->assertSame('fallback', Arr::get(['a', 'b', 'c'], 10, 'fallback'));
        $this->assertSame('fallback', Arr::get(new ArrayObject(['a']), 10, 'fallback'));
    }

    public function testAddWithArrayAccess(): void
    {
        $array = new ArrayObject(['name' => 'larmias']);

        $result = Arr::add($array, 'age', 18);
        $this->assertInstanceOf(ArrayObject::class, $result);
        $this->assertSame(18, $array['age']);

        Arr::add($array, 'meta.city', 'Beijing');
        $this->assertSame('Beijing', $array['meta']['city']);

        Arr::add($array, 'name', 'ignored');
        $this->assertSame('larmias', $array['name']);
    }

    public function testAddUsesLiteralAsteriskAndWritesBackNestedOffsets(): void
    {
        $this->assertSame(['existing' => 1, '*' => 2], Arr::add(['existing' => 1], '*', 2));
        foreach ([new Collection(), new ArrayObject()] as $target) {
            $target['group'] = ['a' => 1];
            Arr::add($target, 'group.b', 2);
            Arr::add($target, 'group.a', 3);
            $this->assertSame(['a' => 1, 'b' => 2], $target['group']);
        }
    }

    public function testExceptWithArrayAccess(): void
    {
        $array = new ArrayObject(['name' => 'larmias', 'age' => 18]);

        $result = Arr::except($array, 'age');

        $this->assertInstanceOf(ArrayObject::class, $result);
        $this->assertSame(['name' => 'larmias'], $array->getArrayCopy());
    }
}
