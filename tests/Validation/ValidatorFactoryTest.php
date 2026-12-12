<?php

declare(strict_types=1);

namespace LarmiasTest\Validation;

use Larmias\Contracts\ValidatorInterface;
use Larmias\Validation\Validator;
use Larmias\Validation\ValidatorFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ValidatorFactoryTest extends TestCase
{
    public function testMakeReturnsValidatorInterface(): void
    {
        $validator = (new ValidatorFactory())->make(
            ['name' => 'John'],
            ['name' => 'required|string'],
            ['name.required' => 'Name required'],
            ['name' => 'Name']
        );

        self::assertInstanceOf(ValidatorInterface::class, $validator);
        self::assertInstanceOf(Validator::class, $validator);
        self::assertFalse($validator->fails());
        self::assertTrue($validator->passes());
        self::assertSame(['name' => 'John'], $validator->validated());
    }
}
