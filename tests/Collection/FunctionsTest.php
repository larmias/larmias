<?php

declare(strict_types=1);

namespace LarmiasTest\Collection;

use Larmias\Collection\Collection;
use Larmias\Collection\LazyCollection;
use Larmias\Contracts\CollectionInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use stdClass;

use function Larmias\Collection\collect;
use function Larmias\Collection\data_fill;
use function Larmias\Collection\data_get;
use function Larmias\Collection\data_set;
use function Larmias\Collection\head;
use function Larmias\Collection\last;
use function Larmias\Collection\lazy_collect;
use function Larmias\Collection\value;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class FunctionsTest extends TestCase
{
    public function testCollectAndLazyCollect(): void
    {
        $this->assertInstanceOf(CollectionInterface::class, collect(['a' => 1]));
        $this->assertSame(['a' => 1], collect(['a' => 1])->all());
        $this->assertSame([], collect()->all());
        $this->assertInstanceOf(LazyCollection::class, lazy_collect([1, 2, 3]));
        $this->assertSame([1, 2, 3], lazy_collect([1, 2, 3])->all());
    }

    public function testDataGet(): void
    {
        $data = [
            'user' => ['name' => 'larmias', 'profile' => ['city' => 'Beijing']],
            'posts' => [['title' => 'a'], ['title' => 'b']],
        ];

        $this->assertSame('larmias', data_get($data, 'user.name'));
        $this->assertSame('Beijing', data_get($data, ['user', 'profile', 'city']));
        $this->assertSame(['a', 'b'], data_get($data, 'posts.*.title'));
        $this->assertSame('fallback', data_get($data, 'user.missing', 'fallback'));
        $this->assertSame($data, data_get($data, null));
        $this->assertSame('default', data_get($data, 'missing', fn () => 'default'));

        $object = new stdClass();
        $object->name = 'larmias';
        $this->assertSame('larmias', data_get($object, 'name'));
        $this->assertSame('larmias', data_get(new Collection([['name' => 'larmias']]), '0.name'));
    }

    public function testDataSet(): void
    {
        $data = ['name' => 'larmias'];
        data_set($data, 'profile.city', 'Beijing');
        $this->assertSame('Beijing', $data['profile']['city']);

        data_set($data, 'name', 'new');
        $this->assertSame('new', $data['name']);

        $data = ['name' => 'larmias'];
        data_set($data, 'name', 'ignored', false);
        $this->assertSame('larmias', $data['name']);
        data_set($data, 'age', 18, false);
        $this->assertSame(18, $data['age']);

        $data = ['users' => [['name' => 'a'], ['name' => 'b']]];
        data_set($data, 'users.*.active', true);
        $this->assertSame([['name' => 'a', 'active' => true], ['name' => 'b', 'active' => true]], $data['users']);
    }

    public function testDataFill(): void
    {
        $data = ['name' => 'larmias', 'profile' => ['city' => 'Beijing']];

        data_fill($data, 'name', 'ignored');
        data_fill($data, 'age', 18);
        data_fill($data, 'profile.country', 'CN');

        $this->assertSame('larmias', $data['name']);
        $this->assertSame(18, $data['age']);
        $this->assertSame('CN', $data['profile']['country']);
    }

    public function testValueHeadAndLast(): void
    {
        $this->assertSame('plain', value('plain'));
        $this->assertSame('computed', value(fn () => 'computed'));
        $this->assertSame(1, head([1, 2, 3]));
        $this->assertSame(3, last([1, 2, 3]));
        $this->assertFalse(head([]));
        $this->assertFalse(last([]));
    }
}
