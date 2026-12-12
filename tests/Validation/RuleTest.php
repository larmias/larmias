<?php

declare(strict_types=1);

namespace LarmiasTest\Validation;

use Closure;
use Larmias\Validation\Rule;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class RuleTest extends TestCase
{
    /**
     * @dataProvider aliasProvider
     */
    public function testAliasesAreNormalized(string $alias, string $expected): void
    {
        self::assertSame($expected, (new Rule($alias))->getName());
    }

    public static function aliasProvider(): array
    {
        return [
            ['>', 'gt'],
            ['>=', 'egt'],
            ['<', 'lt'],
            ['<=', 'elt'],
            ['=', 'eq'],
        ];
    }

    public function testMakeStoresNameAndArguments(): void
    {
        $rule = Rule::make('between', [1, 10]);

        self::assertSame('between', $rule->getName());
        self::assertSame([1, 10], $rule->getArgs());
        self::assertSame('1,10', $rule->format());
    }

    public function testClosureArgumentsFormatAsEmptyString(): void
    {
        $closure = static fn () => true;
        $rule = new Rule('custom', $closure);

        self::assertSame('custom', $rule->getName());
        self::assertInstanceOf(Closure::class, $rule->getArgs());
        self::assertSame('', $rule->format());
    }
}
