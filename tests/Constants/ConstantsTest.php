<?php

declare(strict_types=1);

namespace LarmiasTest\Constants;

use Larmias\Constants\AbstractConstants;
use Larmias\Constants\Annotation\Dict;
use Larmias\Constants\Annotation\Text;
use Larmias\Constants\Exceptions\ConstantsException;
use LarmiasTest\Constants\Enum\UserStatusEnum;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
class ConstantsTest extends TestCase
{
    public function testEq(): void
    {
        $this->assertSame(UserStatusEnum::STATUS_DISABLED->value, 0);
    }

    public function testGetText(): void
    {
        $this->assertSame(UserStatusEnum::getText(UserStatusEnum::STATUS_ENABLED),'启用');
    }

    public function testDictAndNonStringValues(): void
    {
        $this->assertSame('first', FirstConstants::getKey(1));
        $this->assertSame(3, FirstConstants::getCount(1));
        $this->assertNull(FirstConstants::getText(999, [], 'fallback'));
    }

    public function testAllDoesNotMixClasses(): void
    {
        $this->assertSame('first', FirstConstants::getText(1));
        $this->assertSame('second', SecondConstants::getText(1));
        $this->assertSame('first', FirstConstants::getText(1));

        $this->assertArrayNotHasKey(SecondConstants::class, FirstConstants::all());
        $this->assertEqualsCanonicalizing(['text' => 'first', 'key' => 'first', 'count' => 3], FirstConstants::all()[1]);
    }

    public function testInvalidMethodThrows(): void
    {
        $this->expectException(ConstantsException::class);
        $this->expectExceptionMessage('The function is not defined.');

        FirstConstants::missing(1);
    }

    public function testMissingArgumentsThrow(): void
    {
        $this->expectException(ConstantsException::class);
        $this->expectExceptionMessage('The Arguments is required.');

        FirstConstants::getText();
    }
}

class FirstConstants extends AbstractConstants
{
    #[Text('first')]
    #[Dict(['key' => 'first', 'count' => 3])]
    public const STATUS = 1;
}

class SecondConstants extends AbstractConstants
{
    #[Text('second')]
    public const STATUS = 1;
}
