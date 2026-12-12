<?php

declare(strict_types=1);

namespace LarmiasTest\Stringable;

use Larmias\Stringable\StringBuffer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function Larmias\Stringable\str_buffer;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class StringBufferTest extends TestCase
{
    public function testAppendWriteAndToString(): void
    {
        $buffer = new StringBuffer('hello');

        $this->assertSame('hello', $buffer->toString());
        $this->assertSame('hello', (string) $buffer);
        $this->assertSame($buffer, $buffer->append(' world'));
        $this->assertSame('hello world', $buffer->toString());
        $this->assertSame('replaced', $buffer->write('replaced'));
        $this->assertSame('replaced', $buffer->toString());
    }

    public function testPeekTakeAndFlush(): void
    {
        $buffer = str_buffer('abcdef');

        $this->assertInstanceOf(StringBuffer::class, $buffer);
        $this->assertSame(6, $buffer->size());
        $this->assertFalse($buffer->isEmpty());
        $this->assertSame('abc', $buffer->peek(0, 3));
        $this->assertSame('abcdef', $buffer->toString());

        $this->assertSame('cdef', $buffer->take(2));
        $this->assertSame(4, $buffer->size());
        $this->assertSame('cd', $buffer->peek(0, 2));

        $buffer->flush();
        $this->assertTrue($buffer->isEmpty());
        $this->assertSame(0, $buffer->size());
        $this->assertSame('', $buffer->toString());
    }

    public function testPeekOutOfRangeReturnsEmptyString(): void
    {
        $buffer = new StringBuffer('abc');

        $this->assertSame('', $buffer->peek(10));
        $this->assertSame('bc', $buffer->peek(1, 100));
    }

    public function testMultibyteContentUsesByteLength(): void
    {
        $buffer = str_buffer('你好');

        $this->assertSame(6, $buffer->size());
        $this->assertSame('好', $buffer->peek(3, 3));
    }
}
