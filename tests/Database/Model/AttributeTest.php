<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Model;

use InvalidArgumentException;
use Larmias\Database\Model\Concerns\Attribute;
use Larmias\Support\Reflection\ClassInvoker;
use PHPUnit\Framework\TestCase;

/**
 * 为测试 Attribute trait 创建的模拟类
 */
class TestModel
{
    use Attribute;

    /**
     * 模拟模型的主键
     */
    protected string $primaryKey = 'id';

    /**
     * 模拟模型是否存在
     */
    protected bool $exists = false;

    public function isExists(): bool
    {
        return $this->exists;
    }

    /**
     * 获取主键名称
     */
    public function getPrimaryKey(): string
    {
        return $this->primaryKey;
    }

    /**
     * 设置/获取模型存在状态
     */
    public function exists(?bool $exists = null): bool
    {
        if ($exists !== null) {
            $this->exists = $exists;
        }
        return $this->exists;
    }

    /**
     * 获取只读属性
     */
    public function getReadonly(): array
    {
        return $this->readonly;
    }

    /**
     * 设置只读属性
     */
    public function setReadonly(array $readonly): void
    {
        $this->readonly = $readonly;
    }

    /**
     * 模拟关联属性获取（返回false表示没有关联）
     */
    protected function getRelationAttr(string $name)
    {
        return false;
    }

    /**
     * 模拟关联数据获取
     */
    protected function getRelationData(mixed $relationAttr)
    {
        return null;
    }

    public function getFullNameAttr($value, $name): string
    {
        return strtoupper($value);
    }
}

class AttributeTest extends TestCase
{
    private TestModel $model;

    protected function setUp(): void
    {
        $this->model = new TestModel();
    }

    public function testSetAndGetAttribute(): void
    {
        $this->model->setAttribute('name', 'John Doe');
        $this->assertEquals('John Doe', $this->model->getAttribute('name'));
    }

    public function testSetAndGetAttributeWithCustomGetter(): void
    {
        $this->model->setAttribute('fullName', 'john doe');
        $this->assertEquals('JOHN DOE', $this->model->getAttribute('fullName'));
    }

    public function testGetNonExistentAttributeInStrictMode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->model->getAttribute('nonexistent');
    }

    public function testGetNonExistentAttributeInNonStrictMode(): void
    {
        $result = $this->model->getAttribute('nonexistent', false);
        $this->assertNull($result);
    }

    public function testHasAttribute(): void
    {
        $this->assertFalse($this->model->hasAttribute('name'));
        $this->model->setAttribute('name', 'John');
        $this->assertTrue($this->model->hasAttribute('name'));
    }

    public function testRemoveAttribute(): void
    {
        $this->model->setAttribute('name', 'John');
        $this->assertTrue($this->model->hasAttribute('name'));

        $this->model->removeAttribute('name');
        $this->assertFalse($this->model->hasAttribute('name'));
    }

    public function testSetAttributes(): void
    {
        $data = [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'age' => 30
        ];

        $this->model->setAttributes($data);

        $this->assertEquals('John Doe', $this->model->getAttribute('name'));
        $this->assertEquals('john@example.com', $this->model->getAttribute('email'));
        $this->assertEquals(30, $this->model->getAttribute('age'));
    }

    public function testFillWithRawData(): void
    {
        $rawData = [
            'name' => 'John Raw',
            'email' => 'john@raw.com'
        ];

        $this->model->fill($rawData, true);

        $this->assertEquals('John Raw', $this->model->getDataValue('name'));
        $this->assertEquals('john@raw.com', $this->model->getDataValue('email'));
    }

    public function testFillWithoutRawData(): void
    {
        $data = [
            'name' => 'John Filled',
            'email' => 'john@filled.com'
        ];

        $this->model->fill($data, false);

        $this->assertEquals('John Filled', $this->model->getAttribute('name'));
        $this->assertEquals('john@filled.com', $this->model->getAttribute('email'));
    }

    public function testDataMethod(): void
    {
        $data = [
            'name' => 'John Data',
            'email' => 'john@data.com'
        ];

        $this->model->data($data);

        $this->assertEquals('John Data', $this->model->getDataValue('name'));
        $this->assertEquals('john@data.com', $this->model->getDataValue('email'));
    }

    public function testGetAndSetData(): void
    {
        $expected = ['name' => 'John', 'age' => 30];
        $this->model->data($expected);

        $this->assertEquals($expected, $this->model->getData());
    }

    public function testGetAndSetDataValue(): void
    {
        $this->model->setDataValue('name', 'John');
        $this->assertEquals('John', $this->model->getDataValue('name'));
        $this->assertEquals('Default', $this->model->getDataValue('missing', 'Default'));
    }

    public function testGetAndSetOrigin(): void
    {
        $this->model->setDataValue('name', 'John');
        $this->model->refreshOrigin();

        $this->assertEquals('John', $this->model->getOriginValue('name'));
        $this->assertEquals(['name' => 'John'], $this->model->getOrigin());
    }

    public function testGetAndSetOriginValue(): void
    {
        $this->model->refreshOrigin(['name' => 'John']);
        $this->assertEquals('John', $this->model->getOriginValue('name'));
        $this->assertEquals('Default', $this->model->getOriginValue('missing', 'Default'));
    }

    public function testFillableAndGuarded(): void
    {
        $this->model->fillable(['name', 'email']);
        $this->model->guard(['password']);

        $this->assertTrue($this->model->isFillable('name'));
        $this->assertTrue($this->model->isFillable('email'));
        $this->assertFalse($this->model->isFillable('password'));
        $this->assertFalse($this->model->isFillable('other'));

        $this->assertTrue($this->model->isGuarded('password'));
        $this->assertFalse($this->model->isGuarded('name'));
        $this->assertFalse($this->model->isGuarded('other'));
    }

    public function testSchemaBasedFillableCheck(): void
    {
        $this->model->schema([
            'id' => 'int',
            'name' => 'string',
            'email' => 'string'
        ]);

        // 当没有定义fillable时，检查schema
        $this->assertTrue($this->model->isFillable('name'));
        $this->assertFalse($this->model->isFillable('nonexistent_in_schema'));
    }

    public function testGetPrimaryValue(): void
    {
        $this->assertNull($this->model->getPrimaryValue());

        $this->model->setDataValue('id', 123);
        $this->assertEquals(123, $this->model->getPrimaryValue());

        $this->model->setDataValue('id', 'abc');
        $this->assertEquals('abc', $this->model->getPrimaryValue());
    }

    public function testReadOnlyAttribute(): void
    {
        $this->model->setReadonly(['id']);
        $this->model->exists(true); // 模型必须存在才会应用只读规则

        $this->model->setDataValue('id', 123);
        $this->assertEquals(123, $this->model->getAttribute('id'));

        // 尝试修改只读属性，应该不会改变
        $this->model->setAttribute('id', 456);
        $this->assertEquals(123, $this->model->getAttribute('id'));
    }

    public function testTypeCastingInt(): void
    {
        $this->model->cast(['age' => 'int']);
        $this->model->setAttribute('age', '25');
        $this->assertSame(25, $this->model->getAttribute('age'));
        $this->assertIsInt($this->model->getAttribute('age'));
    }

    public function testTypeCastingFloat(): void
    {
        $this->model->cast(['price' => 'float']);
        $this->model->setAttribute('price', '19.99');
        $this->assertSame(19.99, $this->model->getAttribute('price'));
        $this->assertIsFloat($this->model->getAttribute('price'));
    }

    public function testTypeCastingBoolean(): void
    {
        $this->model->cast(['active' => 'bool']);
        $this->model->setAttribute('active', '1');
        $this->assertTrue($this->model->getAttribute('active'));

        $this->model->setAttribute('active', '0');
        $this->assertFalse($this->model->getAttribute('active'));
    }

    public function testTypeCastingArray(): void
    {
        $this->model->cast(['tags' => 'array']);
        $this->model->setAttribute('tags', '["tag1", "tag2"]');
        $this->assertEquals(['tag1', 'tag2'], $this->model->getAttribute('tags'));
        $this->assertIsArray($this->model->getAttribute('tags'));
    }

    public function testTypeCastingObject(): void
    {
        $this->model->cast(['meta' => 'object']);
        $this->model->setAttribute('meta', '{"key": "value"}');
        $obj = $this->model->getAttribute('meta');
        $this->assertInstanceOf(\stdClass::class, $obj);
        $this->assertEquals('value', $obj->key);
    }

    public function testTypeCastingString(): void
    {
        $this->model->cast(['status' => 'string']);
        $this->model->setAttribute('status', 123);
        $this->assertSame('123', $this->model->getAttribute('status'));
        $this->assertIsString($this->model->getAttribute('status'));
    }

    public function testGetChangedData(): void
    {
        $this->model->fill(['name' => 'John', 'email' => 'john@example.com']);
        // 修改数据
        $this->model->setAttribute('name', 'Jane');
        $this->model->setAttribute('age', 25);
        $modelInvoker = ClassInvoker::make($this->model);
        $changed = $modelInvoker->getChangedData();
        $this->assertArrayHasKey('name', $changed);
        $this->assertArrayHasKey('age', $changed);
        $this->assertEquals('Jane', $changed['name']);
        $this->assertEquals(25, $changed['age']);
    }

    public function testRefreshOriginWithSpecificData(): void
    {
        $this->model->setDataValue('name', 'John');
        $this->model->setDataValue('temp', 'temp_value');

        // 只刷新特定字段
        $this->model->refreshOrigin(['name' => 'Jane']);

        // name 应该更新到 origin 中
        $this->assertEquals('Jane', $this->model->getOriginValue('name'));
        // temp 不应该出现在 origin 中（除非 schema 限制影响）
        $this->assertEquals('temp_value', $this->model->getDataValue('temp'));
    }

    public function testGetSchemaAndSetSchema(): void
    {
        $schema = [
            'id' => 'int',
            'name' => 'string',
            'created_at' => 'datetime'
        ];

        $this->model->schema($schema);
        $this->assertEquals($schema, $this->model->getSchema());
    }

    public function testAttributeCaching(): void
    {
        $this->model->setAttribute('cached_attr', 'value1');

        // 第一次获取，会缓存
        $value1 = $this->model->getAttribute('cached_attr');

        $modelInvoker = ClassInvoker::make($this->model);

        // 直接修改底层数据
        $data = $modelInvoker->getProperty('data');
        $data['cached_attr'] = $data;
        $modelInvoker->setProperty('data', $data);

        // 再次获取，应该是缓存的值
        $value2 = $this->model->getAttribute('cached_attr');

        $this->assertEquals('value1', $value1);
        $this->assertEquals('value1', $value2); // 应该与第一次相同，因为有缓存

        // 设置新值会清除缓存
        $this->model->setAttribute('cached_attr', 'value3');
        $value3 = $this->model->getAttribute('cached_attr');

        $this->assertEquals('value3', $value3);
    }

    public function testGetCastType(): void
    {
        $this->model->cast(['name' => 'string']);
        $this->model->schema(['email' => 'string']);
        $modelInvoker = ClassInvoker::make($this->model);
        $this->assertEquals('string', $modelInvoker->getCastType('name'));
        $this->assertEquals('string', $modelInvoker->getCastType('email'));
        $this->assertNull($modelInvoker->getCastType('nonexistent'));
    }
}
