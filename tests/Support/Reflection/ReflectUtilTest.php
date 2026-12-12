<?php

declare(strict_types=1);

namespace LarmiasTest\Reflection\Support;

use Larmias\Support\Reflection\ReflectionManager;
use Larmias\Support\Reflection\ReflectUtil;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ReflectUtilTest extends TestCase
{
    public function testGetClassName()
    {
        $obj = new stdClass();
        $this->assertEquals(stdClass::class, ReflectUtil::getClassName($obj));
        $this->assertEquals(stdClass::class, ReflectUtil::getClassName(stdClass::class));
    }

    public function testClassHasImplement()
    {
        $obj = new TestClassWithInterface();
        $this->assertTrue(ReflectUtil::classHasImplement($obj, TestInterface::class));
        $this->assertFalse(ReflectUtil::classHasImplement($obj, AnotherInterface::class));
    }

    public function testClassHasUseTrait()
    {
        $obj = new TestClassWithTrait();
        $this->assertTrue(ReflectUtil::classHasUseTrait($obj, TestTrait::class));
        $this->assertFalse(ReflectUtil::classHasUseTrait($obj, AnotherTrait::class));
    }

    public function testSetProperty()
    {
        $obj = new TestClassWithProperty();
        $reflectionProperty = ReflectionManager::reflectProperty($obj, 'publicProperty');

        ReflectUtil::setProperty($reflectionProperty, $obj, 'test_value');
        $this->assertEquals('test_value', $obj->publicProperty);
    }

    public function testGetProperty()
    {
        $obj = new TestClassWithProperty();
        $obj->publicProperty = 'test_value';

        $reflectionProperty = ReflectionManager::reflectProperty($obj, 'publicProperty');
        $value = ReflectUtil::getProperty($reflectionProperty, $obj);

        $this->assertEquals('test_value', $value);
    }

    public function testGetPropertyWithPrivateProperty()
    {
        $obj = new TestClassWithPrivateProperty();
        $obj->setPrivateProperty('test_value');

        $reflectionProperty = ReflectionManager::reflectProperty($obj, 'privateProperty');
        $value = ReflectUtil::getProperty($reflectionProperty, $obj);

        $this->assertEquals('test_value', $value);
    }

    public function testGetPropertyAttrs()
    {
        $obj = new TestClassWithMultipleProperties();
        $attrs = ReflectUtil::getPropertyAttrs($obj);

        $this->assertArrayHasKey('publicProperty', $attrs);
        $this->assertArrayHasKey('protectedProperty', $attrs);
        $this->assertArrayHasKey('privateProperty', $attrs);

        // 测试忽略属性
        $attrs = ReflectUtil::getPropertyAttrs($obj, ['protectedProperty']);
        $this->assertArrayNotHasKey('protectedProperty', $attrs);
        $this->assertArrayHasKey('publicProperty', $attrs);
    }

    public function testGetPropertyTypes()
    {
        $reflection = new ReflectionProperty(TestClassWithTypedProperties::class, 'intProperty');
        $type = $reflection->getType();

        $typeInfo = ReflectUtil::getPropertyTypes($type);
        $this->assertEquals('int', $typeInfo['name']);
        $this->assertTrue($typeInfo['isBuiltin']);
        $this->assertFalse($typeInfo['allowNull']);
    }

    public function testGetPropertyVars()
    {
        $obj = new TestClassWithMultipleProperties();

        $vars = ReflectUtil::getPropertyVars($obj, force: true);
        $this->assertArrayHasKey('publicProperty', $vars);
        $this->assertArrayHasKey('protectedProperty', $vars);
        $this->assertArrayHasKey('privateProperty', $vars);
        $this->assertEquals('public_value', $vars['publicProperty']);
        $this->assertEquals('protected_value', $vars['protectedProperty']);
        $this->assertEquals('private_value', $vars['privateProperty']);
    }

    public function testSetPropertyVars()
    {
        $obj = new TestClassWithMultipleProperties();
        $data = [
            'publicProperty' => 'new_public_value',
            'protectedProperty' => 'new_protected_value',
            'privateProperty' => 'new_private_value',
        ];

        ReflectUtil::setPropertyVars($obj, $data, [], true);

        $this->assertEquals('new_public_value', $obj->publicProperty);
        $this->assertEquals('new_protected_value', $obj->getProtectedProperty());
        $this->assertEquals('new_private_value', $obj->getPrivateProperty());
    }

    public function testTypeOf()
    {
        // 测试整数类型转换
        $this->assertEquals(123, ReflectUtil::typeOf('123', 'int'));
        $this->assertEquals(123, ReflectUtil::typeOf('123', 'integer'));

        // 测试字符串类型转换
        $this->assertEquals('123', ReflectUtil::typeOf(123, 'string'));

        // 测试浮点数类型转换
        $this->assertEquals(123.45, ReflectUtil::typeOf('123.45', 'float'));
        $this->assertEquals(123.45, ReflectUtil::typeOf('123.45', 'double'));

        // 测试布尔类型转换
        $this->assertTrue(ReflectUtil::typeOf('1', 'bool'));
        $this->assertFalse(ReflectUtil::typeOf('0', 'bool'));
        $this->assertTrue(ReflectUtil::typeOf('1', 'boolean'));

        // 测试数组类型转换
        $this->assertSame(['1,2,3'], ReflectUtil::typeOf('1,2,3', 'array'));

        // 测试对象类型转换
        $this->assertEquals((object) ['test' => 'value'], ReflectUtil::typeOf(['test' => 'value'], 'object'));
    }

    public function testGetTypeName()
    {
        $this->assertEquals('string', ReflectUtil::getTypeName('string'));
        $this->assertEquals('int', ReflectUtil::getTypeName(['name' => 'int']));
        $this->assertNull(ReflectUtil::getTypeName(['other' => 'value']));
        $this->assertNull(ReflectUtil::getTypeName(null));
    }

    public function testGetDocComment()
    {
        $comment = ReflectUtil::getDocComment(TestClassWithDocComment::class);
        $this->assertStringContainsString('TestClassWithDocComment', $comment);

        $methodComment = ReflectUtil::getDocComment(TestClassWithDocComment::class, 'testMethod');
        $this->assertStringContainsString('Test method', $methodComment);
    }

    public function testGetAllClassesInFile()
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'test');
        $code = "<?php\nnamespace TestNamespace;\nclass TestClass1 {}\nclass TestClass2 {}\n";
        file_put_contents($tempFile, $code);

        $classes = ReflectUtil::getAllClassesInFile($tempFile);
        $this->assertContains('TestNamespace\TestClass1', $classes);
        $this->assertContains('TestNamespace\TestClass2', $classes);

        unlink($tempFile);
    }

    public function testGetAllClassesInFileWithNamespace()
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'test');
        $code = "<?php\nnamespace TestNamespace\\SubNamespace;\nclass TestClass {}\n";
        file_put_contents($tempFile, $code);

        $classes = ReflectUtil::getAllClassesInFile($tempFile);
        $this->assertContains('TestNamespace\SubNamespace\TestClass', $classes);

        unlink($tempFile);
    }

    public function testCheckFileSyntax()
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'test');
        file_put_contents($tempFile, '<?php echo "hello";');

        $result = ReflectUtil::checkFileSyntax($tempFile);
        $this->assertNull($result);

        unlink($tempFile);
    }

    public function testCheckFileSyntaxWithInvalidCode()
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'test');
        file_put_contents($tempFile, '<?php echo "unclosed');

        $result = ReflectUtil::checkFileSyntax($tempFile);
        $this->assertNotNull($result);
        $this->assertIsString($result);

        unlink($tempFile);
    }
}

// 测试用接口和类
interface TestInterface
{
}

interface AnotherInterface
{
}

trait TestTrait
{
}

trait AnotherTrait
{
}

class TestClassWithInterface implements TestInterface
{
}

class TestClassWithTrait
{
    use TestTrait;
}

class TestClassWithProperty
{
    public string $publicProperty = '';
}

class TestClassWithPrivateProperty
{
    private string $privateProperty = '';

    public function setPrivateProperty(string $value): void
    {
        $this->privateProperty = $value;
    }
}

class TestClassWithMultipleProperties
{
    public string $publicProperty = 'public_value';

    protected string $protectedProperty = 'protected_value';

    private string $privateProperty = 'private_value';

    public function getProtectedProperty(): string
    {
        return $this->protectedProperty;
    }

    public function getPrivateProperty(): string
    {
        return $this->privateProperty;
    }
}

class TestClassWithTypedProperties
{
    public int $intProperty;

    public string $stringProperty;

    public ?float $nullableFloatProperty;
}

/**
 * TestClassWithDocComment.
 */
class TestClassWithDocComment
{
    /**
     * Test method.
     */
    public function testMethod()
    {
    }
}
