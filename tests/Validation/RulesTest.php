<?php

declare(strict_types=1);

namespace LarmiasTest\Validation;

use Larmias\Validation\Rule;
use Larmias\Validation\RuleSet;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class RulesTest extends TestCase
{
    public function testParseStringRules(): void
    {
        $rules = new RuleSet('required|between:1,2|email');
        $all = $rules->all();

        self::assertSame(['required', 'between', 'email'], array_keys($all));
        self::assertSame([], $all['required']->getArgs());
        self::assertSame(['1', '2'], $all['between']->getArgs());
        self::assertSame([], $all['email']->getArgs());
    }

    public function testParseArrayRules(): void
    {
        $closure = static fn () => true;
        $rules = new RuleSet([
            'required',
            'length:6',
            'between' => [1, 2],
            'custom' => $closure,
            new Rule('email'),
        ]);
        $all = $rules->all();

        self::assertSame(['required', 'length', 'between', 'custom', 'email'], array_keys($all));
        self::assertSame(['6'], $all['length']->getArgs());
        self::assertSame([1, 2], $all['between']->getArgs());
        self::assertSame($closure, $all['custom']->getArgs());
    }

    public function testHasSupportsSingleAndMultipleNames(): void
    {
        $rules = new RuleSet('required|email');

        self::assertTrue($rules->has('required'));
        self::assertTrue($rules->has(['string', 'email']));
        self::assertFalse($rules->has(['string', 'integer']));
    }

    public function testMergeRulesInstanceAndArray(): void
    {
        $rules = new RuleSet('required');
        $rules->merge(new RuleSet('email'))->merge([
            'min' => new Rule('min', [3]),
        ]);

        self::assertSame(['required', 'email', 'min'], array_keys($rules->all()));
        self::assertSame([3], $rules->all()['min']->getArgs());
    }

    public function testCanIterateRules(): void
    {
        $names = [];
        foreach (new RuleSet('required|email') as $rule) {
            $names[] = $rule->getName();
        }

        self::assertSame(['required', 'email'], $names);
    }
}
