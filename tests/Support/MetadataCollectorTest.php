<?php

declare(strict_types=1);

namespace LarmiasTest\Support;

use Larmias\Support\MetadataCollector;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class MetadataCollectorTest extends TestCase
{
    protected function tearDown(): void
    {
        MetadataFixture::clear();
        parent::tearDown();
    }

    public function testSetGetAndHas(): void
    {
        $this->assertFalse(MetadataFixture::has('name'));
        $this->assertSame('fallback', MetadataFixture::get('name', 'fallback'));

        MetadataFixture::set('name', 'larmias');
        MetadataFixture::set('nested.key', 42);

        $this->assertTrue(MetadataFixture::has('name'));
        $this->assertTrue(MetadataFixture::has('nested.key'));
        $this->assertSame('larmias', MetadataFixture::get('name'));
        $this->assertSame(42, MetadataFixture::get('nested.key'));
        $this->assertSame(
            ['name' => 'larmias', 'nested' => ['key' => 42]],
            MetadataFixture::list()
        );
    }

    public function testClearKeyAndAll(): void
    {
        MetadataFixture::set('a', 1);
        MetadataFixture::set('b', 2);

        MetadataFixture::clear('a');
        $this->assertFalse(MetadataFixture::has('a'));
        $this->assertSame(['b' => 2], MetadataFixture::list());

        MetadataFixture::clear();
        $this->assertSame([], MetadataFixture::list());
    }

    public function testSerializeAndDeserialize(): void
    {
        MetadataFixture::set('name', 'larmias');
        MetadataFixture::set('nested.key', 'value');
        $serialized = MetadataFixture::serialize();

        MetadataFixture::clear();
        $this->assertSame([], MetadataFixture::list());

        $this->assertTrue(MetadataFixture::deserialize($serialized));
        $this->assertSame('larmias', MetadataFixture::get('name'));
        $this->assertSame('value', MetadataFixture::get('nested.key'));
    }
}

class MetadataFixture extends MetadataCollector
{
    protected static array $container = [];
}
