<?php

declare(strict_types=1);

namespace LarmiasTest\Crontab;

use Larmias\Crontab\Parser;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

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
        // 测试有效的 cron 表达式
        $this->assertTrue($this->parser->isValid('* * * * *'));
        $this->assertTrue($this->parser->isValid('0 * * * *'));
        $this->assertTrue($this->parser->isValid('0 1 * * *'));
        $this->assertTrue($this->parser->isValid('0 1 1 * *'));
        $this->assertTrue($this->parser->isValid('0 1 1 1 *'));
        $this->assertTrue($this->parser->isValid('0 1 1 1 1'));
        $this->assertTrue($this->parser->isValid('* * * * * *')); // 包含秒字段
        $this->assertTrue($this->parser->isValid('*/5 * * * *')); // 步长表达式
        $this->assertTrue($this->parser->isValid('1-5 * * * *')); // 范围表达式
        $this->assertTrue($this->parser->isValid('1,2,3 * * * *')); // 列表表达式

        // 测试无效的 cron 表达式
        $this->assertFalse($this->parser->isValid('invalid'));
        $this->assertFalse($this->parser->isValid('0 1 1 1 1 1 1'));
    }

    public function testParseWithStep(): void
    {
        $rule = '*/1 * * * * *'; // 每秒钟执行一次
        $result = $this->parser->parse($rule, time());
        foreach ($result as $value) {
            echo date('Y-m-d H:i:s', $value) . PHP_EOL;
        }
        $this->assertNotEmpty($result);
    }
}
