<?php

declare(strict_types=1);

namespace LarmiasTest\Crontab;

use InvalidArgumentException;
use Larmias\Crontab\Parser;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function mktime;
use function time;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ParserTest extends TestCase
{
    private Parser $parser;

    protected function setUp(): void
    {
        $this->parser = new Parser();
    }

    public function testIsValid(): void
    {
        $valid = [
            '* * * * *',
            '0 * * * *',
            '0 1 * * *',
            '0 1 1 * *',
            '0 1 1 1 *',
            '0 1 1 1 1',
            '* * * * * *',
            '*/5 * * * *',
            '1-5 * * * *',
            '1,2,3 * * * *',
            '1-10/2 * * * *',
            '5/15 * * * *',
        ];
        foreach ($valid as $rule) {
            $this->assertTrue($this->parser->isValid($rule), $rule);
        }

        $invalid = [
            'invalid',
            '0 1 1 1 1 1 1',
            '99 * * * *',
            '60 * * * *',
            '*/0 * * * *',
            '1//2 * * * *',
            '/ * * * *',
            '1- * * * *',
            '5-1 * * * *',
            '1, * * * *',
        ];
        foreach ($invalid as $rule) {
            $this->assertFalse($this->parser->isValid($rule), $rule);
        }
    }

    public function testParseAlignsToMinuteStart(): void
    {
        $start = mktime(10, 0, 37, 6, 15, 2026);
        $expected = [];
        for ($second = 0; $second < 60; $second += 10) {
            $expected[] = mktime(10, 0, 0, 6, 15, 2026) + $second;
        }

        $this->assertSame($expected, $this->parser->parse('*/10 * * * * *', $start));
    }

    public function testParseFiveFieldDefaultsToSecondZero(): void
    {
        $start = mktime(10, 0, 37, 6, 15, 2026);

        $this->assertSame([mktime(10, 0, 0, 6, 15, 2026)], $this->parser->parse('*/5 * * * *', $start));
    }

    public function testParseThrowsForOutOfRangeRule(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->parser->parse('60 * * * *', time());
    }

    public function testParseThrowsForZeroStep(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->parser->parse('*/0 * * * *', time());
    }

    public function testWeekSevenAndNamesAreValid(): void
    {
        $valid = [
            '0 0 * * 7',
            '0 0 * * MON',
            '0 0 * * mon-fri',
            '0 0 * JAN *',
            '0 1 * JAN-MAR *',
        ];
        foreach ($valid as $rule) {
            $this->assertTrue($this->parser->isValid($rule), $rule);
        }
    }

    public function testWeekSevenMatchesSunday(): void
    {
        // 2026-06-14 是周日
        $sunday = mktime(9, 0, 0, 6, 14, 2026);

        $this->assertNotEmpty($this->parser->parse('0 9 * * 7', $sunday));
        $this->assertNotEmpty($this->parser->parse('0 9 * * SUN', $sunday));
    }

    public function testDayAndWeekUseOrSemantics(): void
    {
        // 2026-06-15 是周一（week=1），day=15
        $monday = mktime(9, 0, 0, 6, 15, 2026);

        // 日不匹配但周匹配：标准 cron 应执行
        $this->assertNotEmpty($this->parser->parse('0 9 1 * 1', $monday));
        // 日匹配但周不匹配：同样应执行
        $this->assertNotEmpty($this->parser->parse('0 9 15 * 2', $monday));
        // 两者都不匹配
        $this->assertEmpty($this->parser->parse('0 9 2 * 2', $monday));
    }
}
