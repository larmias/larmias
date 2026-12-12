<?php

declare(strict_types=1);

namespace LarmiasTest\Stringable;

use Larmias\Stringable\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class StrTest extends TestCase
{
    public function testContains()
    {
        // 测试单个字符串
        $this->assertTrue(Str::contains('Hello World', 'World'));
        $this->assertFalse(Str::contains('Hello World', 'Universe'));

        // 测试多个字符串
        $this->assertTrue(Str::contains('Hello World', ['World', 'Universe']));
        $this->assertFalse(Str::contains('Hello World', ['Universe', 'Galaxy']));

        // 测试空字符串
        $this->assertFalse(Str::contains('Hello World', ''));

        // 测试中文字符串
        $this->assertTrue(Str::contains('你好世界', '世界'));
    }

    public function testEndsWith()
    {
        // 测试单个字符串
        $this->assertTrue(Str::endsWith('Hello World', 'World'));
        $this->assertFalse(Str::endsWith('Hello World', 'Hello'));

        // 测试多个字符串
        $this->assertTrue(Str::endsWith('Hello World', ['World', 'Universe']));
        $this->assertFalse(Str::endsWith('Hello World', ['Universe', 'Galaxy']));

        // 测试边界情况
        $this->assertTrue(Str::endsWith('Hello', 'Hello'));
        $this->assertFalse(Str::endsWith('', 'Hello'));
        $this->assertFalse(Str::endsWith('', ''));
    }

    public function testStartsWith()
    {
        // 测试单个字符串
        $this->assertTrue(Str::startsWith('Hello World', 'Hello'));
        $this->assertFalse(Str::startsWith('Hello World', 'World'));

        // 测试多个字符串
        $this->assertTrue(Str::startsWith('Hello World', ['Hello', 'World']));
        $this->assertFalse(Str::startsWith('Hello World', ['World', 'Universe']));

        // 测试边界情况
        $this->assertTrue(Str::startsWith('Hello', 'Hello'));
        $this->assertFalse(Str::startsWith('', 'Hello'));
        $this->assertFalse(Str::startsWith('', ''));
    }

    public function testRandom()
    {
        // 测试数字类型
        $random = Str::random(10, 1);
        $this->assertEquals(10, strlen($random));
        $this->assertMatchesRegularExpression('/^[0-9]+$/', $random);

        // 测试大写字母类型
        $random = Str::random(10, 2);
        $this->assertEquals(10, strlen($random));
        $this->assertMatchesRegularExpression('/^[A-Z]+$/', $random);

        // 测试小写字母类型
        $random = Str::random(10, 3);
        $this->assertEquals(10, strlen($random));
        $this->assertMatchesRegularExpression('/^[a-z]+$/', $random);

        // 测试中文类型
        $random = Str::random(10, 4);
        $this->assertEquals(10, mb_strlen($random));

        // 测试自定义字符
        $random = Str::random(10, 0, 'XYZ');
        $this->assertEquals(10, strlen($random));
    }

    public function testLower()
    {
        $this->assertEquals('hello world', Str::lower('HELLO WORLD'));
        $this->assertEquals('café', Str::lower('CAFÉ'));
        $this->assertEquals('你好', Str::lower('你好'));
    }

    public function testUpper()
    {
        $this->assertEquals('HELLO WORLD', Str::upper('hello world'));
        $this->assertEquals('CAFÉ', Str::upper('café'));
        $this->assertEquals('你好', Str::upper('你好'));
    }

    public function testLength()
    {
        $this->assertEquals(11, Str::length('Hello World'));
        $this->assertEquals(4, Str::length('你好世界')); // 中文字符
        $this->assertEquals(0, Str::length(''));
    }

    public function testSubstr()
    {
        $this->assertEquals('World', Str::substr('Hello World', 6));
        $this->assertEquals('Wor', Str::substr('Hello World', 6, 3));
        $this->assertEquals('Hello', Str::substr('Hello World', 0, 5));
        $this->assertEquals('你好', Str::substr('你好世界', 0, 2)); // 中文字符
    }

    public function testSnake()
    {
        $this->assertEquals('hello_world', Str::snake('HelloWorld'));
        $this->assertEquals('hello_world', Str::snake('helloWorld'));
        $this->assertEquals('hello_world', Str::snake('Hello World'));
        $this->assertEquals('hello-world', Str::snake('HelloWorld', '-'));
        $this->assertEquals('snake_case', Str::snake('snake_case'));

        // 测试缓存
        $this->assertEquals('cached_test', Str::snake('CachedTest'));
        $this->assertEquals('cached_test', Str::snake('CachedTest')); // 从缓存获取
    }

    public function testCamel()
    {
        $this->assertEquals('helloWorld', Str::camel('hello_world'));
        $this->assertEquals('helloWorld', Str::camel('hello-world'));
        $this->assertEquals('helloWorld', Str::camel('HelloWorld'));
        $this->assertEquals('helloWorld', Str::camel('hello World'));

        // 测试缓存
        $this->assertEquals('cachedTest', Str::camel('cached_test'));
        $this->assertEquals('cachedTest', Str::camel('cached_test')); // 从缓存获取
    }

    public function testStudly()
    {
        $this->assertEquals('HelloWorld', Str::studly('hello_world'));
        $this->assertEquals('HelloWorld', Str::studly('hello-world'));
        $this->assertEquals('HelloWorld', Str::studly('hello world'));
        $this->assertEquals('HelloWorld', Str::studly('HelloWorld'));

        // 测试缓存
        $this->assertEquals('CachedTest', Str::studly('cached_test'));
        $this->assertEquals('CachedTest', Str::studly('cached_test')); // 从缓存获取
    }

    public function testConvertNameByType()
    {
        $this->assertEquals('hello_world', Str::convertNameByType('helloWorld', Str::CONVERT_SNAKE));
        $this->assertEquals('helloWorld', Str::convertNameByType('hello_world', Str::CONVERT_CAMEL));
        $this->assertEquals('HelloWorld', Str::convertNameByType('hello_world', Str::CONVERT_STUDLY));
        $this->assertEquals('helloWorld', Str::convertNameByType('helloWorld', 999)); // 无效类型，返回原值
    }

    public function testTitle()
    {
        $this->assertEquals('Hello World', Str::title('hello world'));
        $this->assertEquals('The Quick Brown Fox', Str::title('the quick brown fox'));
        $this->assertEquals('Café', Str::title('café'));
    }

    public function testTemplate()
    {
        $delimiters = ['open' => '${', 'close' => '}'];
        self::assertSame('$25', Str::template('${price}', ['price' => 25]));

        // 使用数组变量
        $content = 'Hello ${name}, you are ${age} years old.';
        $vars = ['name' => 'John', 'age' => '25'];
        $result = Str::template($content, $vars, $delimiters);
        $this->assertEquals('Hello John, you are 25 years old.', $result);

        // 使用闭包变量
        $result = Str::template($content, function ($var) {
            return $var === 'name' ? 'Jane' : '30';
        }, $delimiters);
        $this->assertEquals('Hello Jane, you are 30 years old.', $result);

        // 自定义分隔符
        $content = 'Hello {name}, you are {age} years old.';
        $result = Str::template($content, $vars);
        $this->assertEquals('Hello John, you are 25 years old.', $result);

        // 不存在的变量
        $content = 'Hello ${name}, ${missing} is undefined.';
        $result = Str::template($content, $vars, $delimiters);
        $this->assertEquals('Hello John,  is undefined.', $result);
    }

    public function testIs()
    {
        // 精确匹配
        $this->assertTrue(Str::is('hello', 'hello'));
        $this->assertFalse(Str::is('hello', 'world'));

        // 通配符匹配
        $this->assertTrue(Str::is('hello*', 'hello world'));
        $this->assertTrue(Str::is('h*l*', 'hello world'));
        $this->assertFalse(Str::is('hello*', 'hi world'));

        // 数组模式
        $this->assertTrue(Str::is(['hello*', 'world*'], 'hello there'));
        $this->assertTrue(Str::is(['hello*', 'world*'], 'world peace'));
        $this->assertFalse(Str::is(['hello*', 'world*'], 'goodbye'));

        // 空数组
        $this->assertFalse(Str::is([], 'hello'));
    }

    public function testEncode()
    {
        $content = 'Hello World';
        $encoded = Str::encode($content, 'utf-8', 'utf-8');
        $this->assertEquals($content, $encoded);

        // 中文内容
        $chinese = '你好世界';
        $encoded = Str::encode($chinese, 'utf-8', 'utf-8');
        $this->assertEquals($chinese, $encoded);
    }

    public function testConstants()
    {
        $this->assertEquals(1, Str::CONVERT_SNAKE);
        $this->assertEquals(2, Str::CONVERT_CAMEL);
        $this->assertEquals(3, Str::CONVERT_STUDLY);
    }

    public function testEmptyNeedlesAreIgnored(): void
    {
        $this->assertFalse(Str::contains('abc', ''));
        $this->assertFalse(Str::contains('abc', ['', 'xyz']));
        $this->assertFalse(Str::startsWith('abc', ''));
        $this->assertFalse(Str::startsWith('abc', ['', 'xyz']));
        $this->assertFalse(Str::endsWith('abc', ''));
        $this->assertFalse(Str::endsWith('abc', ['', 'xyz']));
        $this->assertFalse(Str::endsWith('', ''));
    }

    public function testRandomEdgeCases(): void
    {
        $this->assertSame('', Str::random(0));
        $this->assertSame(6, Str::length(Str::random()));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]+$/', Str::random(20));
        $this->assertSame(5, mb_strlen(Str::random(5, 4)));
    }

    public function testIsEscapesRegexCharacters(): void
    {
        $this->assertFalse(Str::is('a.c', 'abc'));
        $this->assertTrue(Str::is('a.c', 'a.c'));
        $this->assertTrue(Str::is('library/*', 'library/foo/bar.php'));
        $this->assertFalse(Str::is('library/*', 'other/foo.php'));
    }

    public function testSnakeCacheIsPerDelimiter(): void
    {
        $this->assertSame('foo-bar', Str::snake('FooBar', '-'));
        $this->assertSame('foo_bar', Str::snake('FooBar'));
        $this->assertSame('foo-bar', Str::snake('FooBar', '-'));
    }
}
