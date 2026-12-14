<?php

declare(strict_types=1);

namespace LarmiasTest\Crontab;

use InvalidArgumentException;
use Larmias\Crontab\Crontab;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class CrontabTest extends TestCase
{
    public function testExecuteTimeDefaultsToZero(): void
    {
        $crontab = new Crontab('* * * * *', static fn () => null, 'default');

        self::assertSame(0, $crontab->getExecuteTime());
        self::assertIsString(json_encode($crontab));
    }

    public function testMutexNameFollowsRenamedTask(): void
    {
        $crontab = new Crontab('* * * * *', static fn () => null, 'before');
        $crontab->setName('after');

        self::assertSame('mutex:after', $crontab->getMutexName());
    }

    public function testCustomMutexNameIsPreserved(): void
    {
        $crontab = new Crontab('* * * * *', static fn () => null, 'before');
        $crontab->setMutexName('custom')->setName('after');

        self::assertSame('custom', $crontab->getMutexName());
    }

    public function testMutexExpiresMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Crontab('* * * * *', static fn () => null, 'ttl'))->setMutexExpires(0);
    }

    public function testParseRestoresSerializedTask(): void
    {
        $crontab = (new Crontab('* * * * *', static fn () => null, 'restored'))->setExecuteTime(123);
        $data = json_decode(json_encode($crontab, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        $restored = Crontab::parse($data);

        self::assertSame('restored', $restored->getName());
        self::assertSame(123, $restored->getExecuteTime());
        self::assertSame('mutex:restored', $restored->getMutexName());
    }

    public function testParseRequiresName(): void
    {
        $this->expectException(UnexpectedValueException::class);
        Crontab::parse(['rule' => '* * * * *', 'handler' => 'strlen']);
    }

    public function testParseRequiresHandler(): void
    {
        $this->expectException(UnexpectedValueException::class);
        Crontab::parse(['name' => 'missing-handler', 'rule' => '* * * * *']);
    }
}
