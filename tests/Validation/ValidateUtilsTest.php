<?php

declare(strict_types=1);

namespace LarmiasTest\Validation;

use InvalidArgumentException;
use Larmias\Validation\Exceptions\RuleException;
use Larmias\Validation\ValidateUtils;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SplFileInfo;
use stdClass;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ValidateUtilsTest extends TestCase
{
    /**
     * 测试 isRequired 方法.
     */
    public function testIsRequired(): void
    {
        $this->assertTrue(ValidateUtils::isRequired('test'));
        $this->assertTrue(ValidateUtils::isRequired(1));
        $this->assertFalse(ValidateUtils::isRequired(null));
        $this->assertFalse(ValidateUtils::isRequired(''));
        $this->assertFalse(ValidateUtils::isRequired([]));
    }

    /**
     * 测试 isAccepted 方法.
     */
    public function testIsAccepted(): void
    {
        $this->assertTrue(ValidateUtils::isAccepted('1'));
        $this->assertTrue(ValidateUtils::isAccepted('on'));
        $this->assertTrue(ValidateUtils::isAccepted('yes'));
        $this->assertFalse(ValidateUtils::isAccepted('0'));
        $this->assertFalse(ValidateUtils::isAccepted('off'));
        $this->assertFalse(ValidateUtils::isAccepted('no'));
    }

    /**
     * 测试 isDate 方法.
     */
    public function testIsDate(): void
    {
        $this->assertTrue(ValidateUtils::isDate('2023-01-01'));
        $this->assertTrue(ValidateUtils::isDate('2023-12-31 23:59:59'));
        $this->assertFalse(ValidateUtils::isDate('invalid-date'));
        $this->assertFalse(ValidateUtils::isDate('2023-13-01'));
        $this->assertFalse(ValidateUtils::isDate([]));
        $this->assertFalse(ValidateUtils::isDate(true));
    }

    /**
     * 测试 isActiveUrl 方法.
     */
    public function testIsActiveUrl(): void
    {
        // 这个测试可能会因为网络连接而失败，所以使用 mock 或者跳过
        $this->markTestSkipped('isActiveUrl depends on network connection');
    }

    /**
     * 测试 isString 方法.
     */
    public function testIsString(): void
    {
        $this->assertTrue(ValidateUtils::isString('hello'));
        $this->assertFalse(ValidateUtils::isString(123));
        $this->assertFalse(ValidateUtils::isString(true));
        $this->assertFalse(ValidateUtils::isString([]));
    }

    /**
     * 测试 isBoolean 方法.
     */
    public function testIsBoolean(): void
    {
        $this->assertTrue(ValidateUtils::isBoolean(true));
        $this->assertTrue(ValidateUtils::isBoolean(false));
        $this->assertTrue(ValidateUtils::isBoolean(0));
        $this->assertTrue(ValidateUtils::isBoolean(1));
        $this->assertTrue(ValidateUtils::isBoolean('0'));
        $this->assertTrue(ValidateUtils::isBoolean('1'));
        $this->assertFalse(ValidateUtils::isBoolean('true'));
        $this->assertFalse(ValidateUtils::isBoolean('false'));
    }

    /**
     * 测试 isNumber 方法.
     */
    public function testIsNumber(): void
    {
        $this->assertTrue(ValidateUtils::isNumber('123'));
        $this->assertTrue(ValidateUtils::isNumber('0'));
        $this->assertFalse(ValidateUtils::isNumber('12.3'));
        $this->assertFalse(ValidateUtils::isNumber('-123'));
        $this->assertFalse(ValidateUtils::isNumber('abc'));
    }

    public function testIsNumeric(): void
    {
        $this->assertTrue(ValidateUtils::isNumeric('123'));
        $this->assertTrue(ValidateUtils::isNumeric('-123'));
        $this->assertTrue(ValidateUtils::isNumeric('12.3'));
        $this->assertFalse(ValidateUtils::isNumeric('abc'));
    }

    /**
     * 测试 isArray 方法.
     */
    public function testIsArray(): void
    {
        $this->assertTrue(ValidateUtils::isArray([]));
        $this->assertTrue(ValidateUtils::isArray(['a', 'b']));
        $this->assertFalse(ValidateUtils::isArray('array'));
        $this->assertFalse(ValidateUtils::isArray(123));
    }

    public function testAlphaRules(): void
    {
        $this->assertTrue(ValidateUtils::isAlpha('abcXYZ'));
        $this->assertFalse(ValidateUtils::isAlpha('abc123'));
        $this->assertTrue(ValidateUtils::isAlphaNum('abc123'));
        $this->assertFalse(ValidateUtils::isAlphaNum('abc-123'));
        $this->assertTrue(ValidateUtils::isAlphaDash('abc-123_def'));
        $this->assertFalse(ValidateUtils::isAlphaDash('abc.123'));
        $this->assertFalse(ValidateUtils::isAlpha([]));
        $this->assertFalse(ValidateUtils::isAlphaNum([]));
        $this->assertFalse(ValidateUtils::isAlpha(''));
    }

    /**
     * 测试 isEmail 方法.
     */
    public function testIsEmail(): void
    {
        $this->assertTrue(ValidateUtils::isEmail('test@example.com'));
        $this->assertTrue(ValidateUtils::isEmail('user.name+tag@example.co.uk'));
        $this->assertFalse(ValidateUtils::isEmail('invalid-email'));
        $this->assertFalse(ValidateUtils::isEmail('@example.com'));
        $this->assertFalse(ValidateUtils::isEmail('test@'));
    }

    /**
     * 测试 isInteger 方法.
     */
    public function testIsInteger(): void
    {
        $this->assertTrue(ValidateUtils::isInteger('123'));
        $this->assertTrue(ValidateUtils::isInteger('-456'));
        $this->assertTrue(ValidateUtils::isInteger('0'));
        $this->assertFalse(ValidateUtils::isInteger('12.34'));
        $this->assertFalse(ValidateUtils::isInteger('abc'));
    }

    /**
     * 测试 isUrl 方法.
     */
    public function testIsUrl(): void
    {
        $this->assertTrue(ValidateUtils::isUrl('http://example.com'));
        $this->assertTrue(ValidateUtils::isUrl('https://www.example.com/path?query=value'));
        $this->assertFalse(ValidateUtils::isUrl('invalid-url'));
        $this->assertTrue(ValidateUtils::isUrl('ftp://example.com'));
        $this->assertFalse(ValidateUtils::isUrl([]));
    }

    /**
     * 测试 isMobile 方法.
     */
    public function testIsMobile(): void
    {
        $this->assertTrue(ValidateUtils::isMobile('13812345678'));
        $this->assertTrue(ValidateUtils::isMobile('15912345678'));
        $this->assertTrue(ValidateUtils::isMobile('18812345678'));
        $this->assertFalse(ValidateUtils::isMobile('12345678901'));
        $this->assertFalse(ValidateUtils::isMobile('1381234567'));
        $this->assertFalse(ValidateUtils::isMobile('abc12345678'));
    }

    /**
     * 测试 isIdCard 方法.
     */
    public function testIsIdCard(): void
    {
        $this->assertTrue(ValidateUtils::isIdCard('11010519491231002X'));
        $this->assertTrue(ValidateUtils::isIdCard('11010519491231002x'));
        $this->assertTrue(ValidateUtils::isIdCard('110105194912310021'));
        $this->assertFalse(ValidateUtils::isIdCard('12345678901234567'));
        $this->assertFalse(ValidateUtils::isIdCard('invalid-id-card'));
    }

    /**
     * 测试 isZip 方法.
     */
    public function testIsZip(): void
    {
        $this->assertTrue(ValidateUtils::isZip('123456'));
        $this->assertFalse(ValidateUtils::isZip('12345'));
        $this->assertFalse(ValidateUtils::isZip('1234567'));
        $this->assertFalse(ValidateUtils::isZip('abc123'));
        $this->assertFalse(ValidateUtils::isZip('abc123456def'));
    }

    /**
     * 测试 isMacAddr 方法.
     */
    public function testIsMacAddr(): void
    {
        $this->assertTrue(ValidateUtils::isMacAddr('00:1A:2B:3C:4D:5E'));
        $this->assertTrue(ValidateUtils::isMacAddr('AA-BB-CC-DD-EE-FF'));
        $this->assertFalse(ValidateUtils::isMacAddr('invalid-mac'));
        $this->assertFalse(ValidateUtils::isMacAddr('00:1A:2B:3C:4D:5Z'));
    }

    /**
     * 测试 isFloat 方法.
     */
    public function testIsFloat(): void
    {
        $this->assertTrue(ValidateUtils::isFloat('12.34'));
        $this->assertTrue(ValidateUtils::isFloat('-56.78'));
        $this->assertTrue(ValidateUtils::isFloat('0.0'));
        $this->assertTrue(ValidateUtils::isFloat('123'));
        $this->assertFalse(ValidateUtils::isFloat('abc'));
    }

    /**
     * 测试 isFile 方法.
     */
    public function testIsFile(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'test');
        $file = new SplFileInfo($tempFile);

        $this->assertTrue(ValidateUtils::isFile($file));
        $this->assertFalse(ValidateUtils::isFile('not-a-file-object'));

        unlink($tempFile);
    }

    /**
     * 测试 isImage 方法.
     */
    public function testIsImage(): void
    {
        // 创建临时图片文件进行测试
        $tempFile = tempnam(sys_get_temp_dir(), 'test');
        file_put_contents($tempFile, base64_decode('/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQH/2wBDAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQH/wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAv/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwA/gA=='));
        $image = new SplFileInfo($tempFile);

        $this->assertTrue(ValidateUtils::isImage($image));
        $this->assertFalse(ValidateUtils::isImage(new stdClass()));

        unlink($tempFile);
    }

    /**
     * 测试 max 方法.
     */
    public function testMax(): void
    {
        $this->assertTrue(ValidateUtils::max(5, 10));
        $this->assertTrue(ValidateUtils::max(10, 10));
        $this->assertFalse(ValidateUtils::max(15, 10));
    }

    /**
     * 测试 min 方法.
     */
    public function testMin(): void
    {
        $this->assertTrue(ValidateUtils::min(15, 10));
        $this->assertTrue(ValidateUtils::min(10, 10));
        $this->assertFalse(ValidateUtils::min(5, 10));
    }

    /**
     * 测试 in 方法.
     */
    public function testIn(): void
    {
        $this->assertTrue(ValidateUtils::in('a', ['a', 'b', 'c']));
        $this->assertFalse(ValidateUtils::in('d', ['a', 'b', 'c']));
        $this->assertFalse(ValidateUtils::in(4, [1, 2, 3]));
        $this->assertTrue(ValidateUtils::in('1', [1, 2, 3]));
        $this->assertTrue(ValidateUtils::in('0', ['0']));
        $this->assertFalse(ValidateUtils::in(false, [0]));

        // 测试参数作为数组传递的情况
        $this->assertTrue(ValidateUtils::in('x', 'x', 'y', 'z'));
    }

    /**
     * 测试 notIn 方法.
     */
    public function testNotIn(): void
    {
        $this->assertTrue(ValidateUtils::notIn('d', ['a', 'b', 'c']));
        $this->assertFalse(ValidateUtils::notIn('a', ['a', 'b', 'c']));
    }

    /**
     * 测试 between 方法.
     */
    public function testBetween(): void
    {
        $this->assertTrue(ValidateUtils::between(5, 1, 10));
        $this->assertTrue(ValidateUtils::between(1, 1, 10));
        $this->assertTrue(ValidateUtils::between(10, 1, 10));
        $this->assertFalse(ValidateUtils::between(0, 1, 10));
        $this->assertFalse(ValidateUtils::between(11, 1, 10));
    }

    /**
     * 测试 notBetween 方法.
     */
    public function testNotBetween(): void
    {
        $this->assertTrue(ValidateUtils::notBetween(0, 1, 10));
        $this->assertTrue(ValidateUtils::notBetween(11, 1, 10));
        $this->assertFalse(ValidateUtils::notBetween(5, 1, 10));
    }

    /**
     * 测试 length 方法.
     */
    public function testLength(): void
    {
        $this->assertTrue(ValidateUtils::length(5, 5));
        $this->assertFalse(ValidateUtils::length(5, 10));
    }

    public function testDigitsAndDistinct(): void
    {
        $this->assertTrue(ValidateUtils::digits('123456', 6));
        $this->assertFalse(ValidateUtils::digits('12345', 6));
        $this->assertFalse(ValidateUtils::digits('123a56', 6));
        $this->assertTrue(ValidateUtils::digitsBetween('12345', 4, 6));
        $this->assertFalse(ValidateUtils::digitsBetween('123', 4, 6));
        $this->assertTrue(ValidateUtils::distinct([1, 2, 3]));
        $this->assertFalse(ValidateUtils::distinct([1, 2, 2]));
        $this->assertFalse(ValidateUtils::distinct('not-array'));
    }

    public function testJsonAndUuid(): void
    {
        $this->assertTrue(ValidateUtils::isJson('{"name":"larmias"}'));
        $this->assertTrue(ValidateUtils::isJson('[1,2,3]'));
        $this->assertFalse(ValidateUtils::isJson('{invalid-json}'));
        $this->assertFalse(ValidateUtils::isJson(['name' => 'larmias']));
        $this->assertTrue(ValidateUtils::isUuid('550e8400-e29b-41d4-a716-446655440000'));
        $this->assertFalse(ValidateUtils::isUuid('not-a-uuid'));
    }

    /**
     * 测试 dateFormat 方法.
     */
    public function testDateFormat(): void
    {
        $this->assertTrue(ValidateUtils::dateFormat('2023-01-01', 'Y-m-d'));
        $this->assertTrue(ValidateUtils::dateFormat('2023/01/01', 'Y/m/d'));
        $this->assertFalse(ValidateUtils::dateFormat('2023-01-01', 'Y/m/d'));
        $this->assertFalse(ValidateUtils::dateFormat('invalid-date', 'Y-m-d'));
        $this->assertFalse(ValidateUtils::dateFormat([], 'Y-m-d'));
    }

    /**
     * 测试 regex 方法.
     */
    public function testRegex(): void
    {
        $this->assertTrue(ValidateUtils::regex('hello', '/^hello$/'));
        $this->assertTrue(ValidateUtils::regex('hello', 'hello'));  // 自动添加边界
        $this->assertFalse(ValidateUtils::regex('world', '/^hello$/'));
        $this->assertFalse(ValidateUtils::regex('hello', 'ell'));  // 不匹配整个字符串
    }

    /**
     * 测试 filter 方法.
     */
    public function testFilter(): void
    {
        $this->assertTrue(ValidateUtils::filter('test@example.com', FILTER_VALIDATE_EMAIL));
        $this->assertTrue(ValidateUtils::filter('192.168.1.1', FILTER_VALIDATE_IP));
        $this->assertFalse(ValidateUtils::filter('invalid-email', FILTER_VALIDATE_EMAIL));
    }

    /**
     * 测试 checkFileMime 方法.
     */
    public function testCheckFileMime(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'test');
        file_put_contents($tempFile, 'test content');

        $file = new SplFileInfo($tempFile);
        $this->assertFalse(ValidateUtils::checkFileMime($file, ['image/jpeg', 'image/png'])); // 文本文件不是图像
        $this->assertFalse(ValidateUtils::checkFileMime($tempFile . '.missing', ['text/plain']));

        unlink($tempFile);
    }

    /**
     * 测试 checkFileExt 方法.
     */
    public function testCheckFileExt(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'test');
        $txtFile = $tempFile . '.txt';
        rename($tempFile, $txtFile);
        $tempFile = $txtFile;
        $file = new SplFileInfo($tempFile);

        $this->assertTrue(ValidateUtils::checkFileExt($file, ['txt', 'doc']));
        $this->assertFalse(ValidateUtils::checkFileExt($file, ['jpg', 'png']));

        if (is_file($tempFile)) {
            unlink($tempFile);
        }
    }

    /**
     * 测试 getSize 方法.
     */
    public function testGetSize(): void
    {
        // 数组大小
        $this->assertEquals(3, ValidateUtils::getSize([1, 2, 3]));

        // 字符串长度
        $this->assertEquals(5, ValidateUtils::getSize('hello'));

        // 数值
        $this->assertEquals(42, ValidateUtils::getSize(42, true));  // numeric = true
        $this->assertEquals(2, ValidateUtils::getSize(42, false));  // numeric = false (视为字符串)
    }

    /**
     * 测试 compare 方法.
     */
    public function testCompare(): void
    {
        $this->assertTrue(ValidateUtils::compare(5, 3, '>'));
        $this->assertTrue(ValidateUtils::compare(3, 5, '<'));
        $this->assertTrue(ValidateUtils::compare(5, 5, '='));
        $this->assertTrue(ValidateUtils::compare(5, 5, '>='));
        $this->assertTrue(ValidateUtils::compare(5, 3, '>='));
        $this->assertTrue(ValidateUtils::compare(3, 5, '<='));
        $this->assertTrue(ValidateUtils::compare(5, 5, '<='));
        $this->assertFalse(ValidateUtils::compare([], 1, '='));
    }

    /**
     * 测试 compare 方法抛出异常.
     */
    public function testCompareThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ValidateUtils::compare(1, 2, 'invalid_operator');
    }

    /**
     * 测试 is 方法.
     */
    public function testIs(): void
    {
        $this->assertTrue(ValidateUtils::is('test', 'string'));
        $this->assertTrue(ValidateUtils::is(123, 'number'));
        $this->assertTrue(ValidateUtils::is('123', 'integer'));
        $this->assertTrue(ValidateUtils::is('test@example.com', 'email'));
    }

    /**
     * 测试 is 方法对未知规则抛出异常.
     */
    public function testIsWithUnknownRule(): void
    {
        $this->expectException(RuleException::class);
        ValidateUtils::is('test', 'unknown_rule');
    }

    /**
     * 测试 __callStatic 方法.
     */
    public function testCallStatic(): void
    {
        $this->assertTrue(ValidateUtils::isString('hello'));
        $this->assertFalse(ValidateUtils::isString(123));
    }

    /**
     * 测试 __callStatic 方法对未知方法抛出异常.
     */
    public function testCallStaticWithUnknownMethod(): void
    {
        $this->expectException(RuntimeException::class);
        ValidateUtils::unknownMethod('test');
    }
}
