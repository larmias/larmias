<?php

declare(strict_types=1);

namespace LarmiasTest\Support\Reflection;

use Larmias\Support\Reflection\DocGenerator;
use LarmiasTest\Support\TestCase;
use PHPUnit\Framework\Attributes\Group;
use ReflectionMethod;
use ReflectionProperty;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class DocGeneratorTest extends TestCase
{
    public function testFormatValue(): void
    {
        $this->assertSame('null', DocGenerator::formatValue(null));
        $this->assertSame('true', DocGenerator::formatValue(true));
        $this->assertSame('false', DocGenerator::formatValue(false));
        $this->assertSame("'it\\'s'", DocGenerator::formatValue("it's"));
        $this->assertSame('[]', DocGenerator::formatValue([1, 2]));
        $this->assertSame('12', DocGenerator::formatValue(12));
        $this->assertSame('1.5', DocGenerator::formatValue(1.5));
    }

    public function testFormatType(): void
    {
        $nullable = new ReflectionProperty(DocFixtureForGenerator::class, 'nullable');
        $union = new ReflectionProperty(DocFixtureForGenerator::class, 'union');
        $plain = new ReflectionProperty(DocFixtureForGenerator::class, 'plain');

        $this->assertSame('string|null', DocGenerator::formatType($nullable->getType()));
        $this->assertSame('string|int', DocGenerator::formatType($union->getType()));
        $this->assertSame('int', DocGenerator::formatType($plain->getType()));
    }

    public function testFormatMethodParamsAndReturnType(): void
    {
        $method = new ReflectionMethod(DocFixtureForGenerator::class, 'collect');

        $this->assertSame('string &$value, int ...$numbers', DocGenerator::formatMethodParams($method));
        $this->assertSame('void', DocGenerator::formatMethodReturnType($method));
        $this->assertSame('@method static void collect(string &$value, int ...$numbers)', DocGenerator::generateMethodDocLine($method));
        $this->assertSame('@method void collect(string &$value, int ...$numbers)', DocGenerator::generateMethodDocLine($method, false));
    }

    public function testReturnTypeFallsBackToDocComment(): void
    {
        $method = new ReflectionMethod(DocFixtureForGenerator::class, 'documented');

        $this->assertSame('string', DocGenerator::formatMethodReturnType($method));
    }

    public function testGetVisibility(): void
    {
        $fixture = DocFixtureForGenerator::class;

        $this->assertSame('public', DocGenerator::getVisibility(new ReflectionMethod($fixture, 'collect')));
        $this->assertSame('protected', DocGenerator::getVisibility(new ReflectionMethod($fixture, 'protectedMethod')));
        $this->assertSame('private', DocGenerator::getVisibility(new ReflectionMethod($fixture, 'privateMethod')));
    }
}

class DocFixtureForGenerator
{
    public ?string $nullable = null;

    public int|string $union = 1;

    public int $plain = 0;

    public function collect(string &$value, int ...$numbers): void
    {
    }

    /**
     * @return string
     */
    public function documented()
    {
        return 'value';
    }

    protected function protectedMethod(): void
    {
    }

    private function privateMethod(): void
    {
    }
}
