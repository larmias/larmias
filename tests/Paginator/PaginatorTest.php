<?php

declare(strict_types=1);

namespace LarmiasTest\Paginator;

use DomainException;
use Larmias\Collection\Collection;
use Larmias\Paginator\Driver\Bootstrap;
use Larmias\Paginator\Paginator;
use Larmias\Support\Reflection\ClassInvoker;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Traversable;

/**
 * 实现抽象类的测试用例.
 */
class TestPaginator extends Paginator
{
    public function render(): string
    {
        return 'test render output';
    }
}

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class PaginatorTest extends TestCase
{
    protected TestPaginator $paginator;

    public function testConstructSimplePaginator(): void
    {
        $items = [1, 2, 3, 4, 5];
        $paginator = new TestPaginator($items, 3, 1, null, true);
        $paginator = ClassInvoker::make($paginator);

        $this->assertTrue($paginator->simple);
        $this->assertCount(3, $paginator->items());
        $this->assertEquals([1, 2, 3], $paginator->items());
        $this->assertTrue($paginator->hasMore);
    }

    public function testConstructFullPaginator(): void
    {
        $items = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10];
        $paginator = new TestPaginator($items, 3, 2, 10, false);
        $paginator = ClassInvoker::make($paginator);

        $this->assertFalse($paginator->simple);
        $this->assertEquals(10, $paginator->total());
        $this->assertEquals(4, $paginator->lastPage());
        $this->assertEquals(2, $paginator->currentPage());
        $this->assertTrue($paginator->hasMore);
    }

    public function testMakeMethodCreatesBootstrapPaginator(): void
    {
        $items = [1, 2, 3, 4, 5];
        $paginator = TestPaginator::make($items, 2, 1, 5);

        $this->assertInstanceOf(Bootstrap::class, $paginator);
        $this->assertEquals(1, $paginator->currentPage());
        $this->assertEquals(2, $paginator->listRows());
        $this->assertEquals(5, $paginator->total());
    }

    public function testMakeMethodWithCustomMaker(): void
    {
        $customMaker = function ($items, $listRows, $currentPage, $total, $simple, $options) {
            return new class($items, $listRows, $currentPage, $total, $simple, $options) extends TestPaginator {
                public function render(): string
                {
                    return 'custom render';
                }
            };
        };

        TestPaginator::maker($customMaker);

        $items = [1, 2, 3];
        $paginator = TestPaginator::make($items, 2, 1, 3);

        $this->assertInstanceOf(TestPaginator::class, $paginator);
    }

    public function testSetCurrentPage(): void
    {
        $items = [1, 2, 3, 4, 5];
        $paginator = new TestPaginator($items, 2, 1, 10, false);

        $result = $this->invokeMethod($paginator, 'setCurrentPage', [5]);
        $this->assertEquals(5, $result);

        // 测试超出最大页数的情况
        $result = $this->invokeMethod($paginator, 'setCurrentPage', [10]);
        $this->assertEquals(5, $result); // 应该返回最大页数5
    }

    public function testUrlGeneration(): void
    {
        $items = [1, 2, 3];
        $options = [
            'path' => '/test',
            'query' => ['sort' => 'name'],
            'var_page' => 'p',
        ];
        $paginator = new TestPaginator($items, 2, 1, 6, false, $options);

        $url = $this->invokeMethod($paginator, 'url', [2]);
        $this->assertEquals('/test?sort=name&p=2', $url);
    }

    public function testUrlGenerationWithPagePlaceholder(): void
    {
        $items = [1, 2, 3];
        $options = [
            'path' => '/page/[PAGE]',
            'query' => ['filter' => 'active'],
        ];
        $paginator = new TestPaginator($items, 2, 1, 6, false, $options);

        $url = $this->invokeMethod($paginator, 'url', [3]);
        $this->assertEquals('/page/3?filter=active', $url);
    }

    public function testGetCurrentPage(): void
    {
        $defaultPage = TestPaginator::getCurrentPage('page', 1);
        $this->assertEquals(1, $defaultPage);

        // 设置自定义解析器
        $resolver = function ($varPage) {
            return 5;
        };
        TestPaginator::currentPageResolver($resolver);

        $customPage = TestPaginator::getCurrentPage();
        $this->assertEquals(5, $customPage);
    }

    public function testGetCurrentPath(): void
    {
        // 设置自定义解析器
        $resolver = function () {
            return '/custom/path';
        };
        TestPaginator::currentPathResolver($resolver);

        $customPath = TestPaginator::getCurrentPath();
        $this->assertEquals('/custom/path', $customPath);
    }

    public function testTotalMethodThrowsExceptionForSimplePaginator(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('not support total');

        $items = [1, 2, 3];
        $paginator = new TestPaginator($items, 2, 1, null, true);
        $paginator->total();
    }

    public function testLastPageMethodThrowsExceptionForSimplePaginator(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('not support last');

        $items = [1, 2, 3];
        $paginator = new TestPaginator($items, 2, 1, null, true);
        $paginator->lastPage();
    }

    public function testListRowsReturnsCorrectValue(): void
    {
        $items = [1, 2, 3, 4, 5];
        $paginator = new TestPaginator($items, 3, 1, 5);

        $this->assertEquals(3, $paginator->listRows());
    }

    public function testCurrentPageReturnsCorrectValue(): void
    {
        $items = [1, 2, 3, 4, 5];
        $paginator = new TestPaginator($items, 2, 3, 10);

        $this->assertEquals(3, $paginator->currentPage());
    }

    public function testHasPages(): void
    {
        // 测试有分页的情况
        $items = [1, 2, 3, 4, 5];
        $paginator = new TestPaginator($items, 2, 2, 10);
        $this->assertTrue($paginator->hasPages());

        // 测试无分页的情况（第一页且无更多）
        $items = [1, 2];
        $paginator = new TestPaginator($items, 3, 1, 2);
        $this->assertFalse($paginator->hasPages());
    }

    public function testGetUrlRange(): void
    {
        $items = [1, 2, 3, 4, 5];
        $options = ['path' => '/test'];
        $paginator = new TestPaginator($items, 2, 1, 10, false, $options);

        $range = $paginator->getUrlRange(2, 4);

        $this->assertIsArray($range);
        $this->assertCount(3, $range);
        $this->assertEquals('/test?page=2', $range[2]);
        $this->assertEquals('/test?page=3', $range[3]);
        $this->assertEquals('/test?page=4', $range[4]);
    }

    public function testFragment(): void
    {
        $items = [1, 2, 3];
        $paginator = new TestPaginator($items, 2, 1, 6);
        $paginator = ClassInvoker::make($paginator);

        $result = $paginator->fragment('section');
        $this->assertInstanceOf(Paginator::class, $result);
        $this->assertEquals('section', $paginator->options['fragment']);
    }

    public function testAppends(): void
    {
        $items = [1, 2, 3];
        $paginator = new TestPaginator($items, 2, 1, 6);
        $paginator = ClassInvoker::make($paginator);

        $result = $paginator->appends(['search' => 'keyword', 'category' => 'tech']);
        $this->assertInstanceOf(Paginator::class, $result);
        $this->assertEquals('keyword', $paginator->options['query']['search']);
        $this->assertEquals('tech', $paginator->options['query']['category']);
    }

    public function testItemsReturnsArray(): void
    {
        $items = [1, 2, 3, 4, 5];
        $paginator = new TestPaginator($items, 2, 1, 5);

        $this->assertEquals($items, $paginator->items());
    }

    public function testGetCollection(): void
    {
        $items = [1, 2, 3, 4, 5];
        $paginator = new TestPaginator($items, 2, 1, 5);

        $collection = $paginator->getCollection();
        $this->assertInstanceOf(Collection::class, $collection);
        $this->assertEquals($items, $collection->all());
    }

    public function testIsEmpty(): void
    {
        $emptyItems = [];
        $paginator = new TestPaginator($emptyItems, 2, 1, 0);

        $this->assertTrue($paginator->isEmpty());

        $nonEmptyItems = [1, 2, 3];
        $paginator = new TestPaginator($nonEmptyItems, 2, 1, 3);

        $this->assertFalse($paginator->isEmpty());
    }

    public function testEach(): void
    {
        $items = [1, 2, 3];
        $paginator = new TestPaginator($items, 2, 1, 3);

        $sum = 0;
        $result = $paginator->each(function ($item, $key) use (&$sum) {
            $sum += $item;
        });

        $this->assertInstanceOf(Paginator::class, $result);
        $this->assertEquals(6, $sum);
    }

    public function testIteratorAggregate(): void
    {
        $items = [1, 2, 3];
        $paginator = new TestPaginator($items, 2, 1, 3);

        $iterator = $paginator->getIterator();
        $this->assertInstanceOf(Traversable::class, $iterator);

        $values = [];
        foreach ($iterator as $value) {
            $values[] = $value;
        }

        $this->assertEquals([1, 2, 3], $values);
    }

    public function testArrayAccess(): void
    {
        $items = ['a' => 1, 'b' => 2, 'c' => 3];
        $paginator = new TestPaginator($items, 5, 1, 3);

        // Test offsetExists
        $this->assertTrue($paginator->offsetExists('a'));
        $this->assertFalse($paginator->offsetExists('d'));

        // Test offsetGet
        $this->assertEquals(1, $paginator->offsetGet('a'));

        // Test offsetSet
        $paginator->offsetSet('d', 4);
        $this->assertEquals(4, $paginator->offsetGet('d'));

        // Test offsetUnset
        $paginator->offsetUnset('d');
        $this->assertFalse($paginator->offsetExists('d'));
    }

    public function testCount(): void
    {
        $items = [1, 2, 3, 4, 5];
        $paginator = new TestPaginator($items, 2, 1, 5);

        $this->assertEquals(5, $paginator->count());
    }

    public function testToString(): void
    {
        $items = [1, 2, 3];
        $paginator = new TestPaginator($items, 2, 1, 3);

        $this->assertEquals('test render output', (string) $paginator);
    }

    public function testToArray(): void
    {
        $items = [1, 2, 3];
        $paginator = new TestPaginator($items, 2, 2, 6);

        $array = $paginator->toArray();

        $this->assertIsArray($array);
        $this->assertEquals(6, $array['total']);
        $this->assertEquals(2, $array['per_page']);
        $this->assertEquals(2, $array['current_page']);
        $this->assertIsArray($array['data']);
        $this->assertCount(3, $array['data']);
    }

    public function testToArrayForSimplePaginator(): void
    {
        $items = [1, 2, 3];
        $paginator = new TestPaginator($items, 2, 1, null, true);

        $array = $paginator->toArray();

        $this->assertIsArray($array);
        $this->assertNull($array['total']); // 简洁模式不支持total
        $this->assertEquals(2, $array['per_page']);
        $this->assertEquals(1, $array['current_page']);
        $this->assertIsArray($array['data']);
    }

    public function testJsonSerialize(): void
    {
        $items = [1, 2, 3];
        $paginator = new TestPaginator($items, 2, 2, 6);

        $jsonSerializable = $paginator->jsonSerialize();

        $this->assertIsArray($jsonSerializable);
        $this->assertEquals($paginator->toArray(), $jsonSerializable);
    }

    public function testMagicCallDelegatesToCollection(): void
    {
        $items = [1, 2, 3, 4, 5];
        $paginator = new TestPaginator($items, 2, 1, 5);

        // 测试调用集合方法
        $filtered = $paginator->filter(fn ($item) => $item > 2);

        $this->assertInstanceOf(Paginator::class, $filtered);
        $this->assertEquals([3, 4, 5], $paginator->values()->items());
    }

    public function testMagicCallReturnsNonCollectionResult(): void
    {
        $items = [1, 2, 3, 4, 5];
        $paginator = new TestPaginator($items, 2, 1, 5);

        // 测试调用返回非集合结果的方法
        $sum = $paginator->sum();

        $this->assertEquals(15, $sum);
    }

    public function testOptionsInitialization(): void
    {
        $items = [1, 2, 3];
        $options = [
            'var_page' => 'custom_page',
            'path' => '/custom',
            'query' => ['filter' => 'value'],
            'fragment' => 'section',
        ];
        $paginator = new TestPaginator($items, 2, 1, 6, false, $options);
        $paginator = ClassInvoker::make($paginator);

        $this->assertEquals('custom_page', $paginator->options['var_page']);
        $this->assertEquals('/custom', $paginator->options['path']);
        $this->assertEquals(['filter' => 'value'], $paginator->options['query']);
        $this->assertEquals('section', $paginator->options['fragment']);
    }

    public function testPathNormalization(): void
    {
        $items = [1, 2, 3];
        $options = ['path' => '/test/'];
        $paginator = new TestPaginator($items, 2, 1, 6, false, $options);
        $paginator = ClassInvoker::make($paginator);

        $this->assertEquals('/test', $paginator->options['path']);
    }

    /**
     * 使用反射调用私有/受保护方法的辅助函数.
     *
     * @return mixed
     */
    private function invokeMethod(object $object, string $methodName, array $parameters = [])
    {
        return ClassInvoker::make($object)->invoke($methodName, $parameters);
    }
}
