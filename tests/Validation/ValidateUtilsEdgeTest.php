<?php

declare(strict_types=1);

namespace LarmiasTest\Validation;

use Larmias\Validation\Exceptions\RuleException;
use Larmias\Validation\ValidateUtils;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ValidateUtilsEdgeTest extends TestCase
{
    public function testNumberAndNumericRules(): void
    {
        $this->assertTrue(ValidateUtils::is('123', 'number'));
        $this->assertFalse(ValidateUtils::is('-1', 'number'));
        $this->assertTrue(ValidateUtils::is('-1.5', 'numeric'));
        $this->assertFalse(ValidateUtils::is(true, 'numeric'));
    }

    public function testBooleanRuleUsesStrictValues(): void
    {
        $this->assertTrue(ValidateUtils::is('true', 'boolean') === false);
        $this->assertTrue(ValidateUtils::is('1', 'bool'));
        $this->assertTrue(ValidateUtils::is(0, 'boolean'));
        $this->assertFalse(ValidateUtils::is('yes', 'boolean'));
    }

    public function testJsonAndUuidRules(): void
    {
        $this->assertTrue(ValidateUtils::is('{"a":1}', 'json'));
        $this->assertFalse(ValidateUtils::is('{invalid', 'json'));
        $this->assertTrue(ValidateUtils::is('550e8400-e29b-41d4-a716-446655440000', 'uuid'));
        $this->assertFalse(ValidateUtils::is('not-a-uuid', 'uuid'));
    }

    public function testCompareOperators(): void
    {
        $this->assertTrue(ValidateUtils::compare(2, 1, '>'));
        $this->assertTrue(ValidateUtils::compare(1, 1, '>='));
        $this->assertTrue(ValidateUtils::compare(1, '1', '='));
        $this->assertFalse(ValidateUtils::compare(2, 1, '<='));
    }

    public function testGetSize(): void
    {
        $this->assertSame(3, ValidateUtils::getSize([1, 2, 3]));
        $this->assertSame(3, ValidateUtils::getSize('abc'));
        $this->assertSame(4, ValidateUtils::getSize(12.5));
        $this->assertSame(12.5, ValidateUtils::getSize(12.5, true));
    }

    public function testUnknownRuleThrows(): void
    {
        $this->expectException(RuleException::class);
        ValidateUtils::is('value', 'notARealRule');
    }
}
