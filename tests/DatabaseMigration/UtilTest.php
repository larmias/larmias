<?php

declare(strict_types=1);

namespace LarmiasTest\DatabaseMigration;

use Larmias\Database\Migration\Config\Config;
use Larmias\Database\Migration\Util\Util;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class UtilTest extends TestCase
{
    public function testMapFileNameToClassName(): void
    {
        self::assertSame('CreateUsers', Util::mapFileNameToClassName('20261220120500_create_users.php'));
        self::assertSame('V20261220120500', Util::mapFileNameToClassName('20261220120500.php'));
    }

    public function testToSnakeCase(): void
    {
        self::assertSame('_create_users', Util::toSnakeCase('CreateUsers'));
        self::assertSame('_add_v_2_column', Util::toSnakeCase('AddV2Column'));
    }

    public function testVersionFromFileName(): void
    {
        self::assertSame(20261220120500, Util::getVersionFromFileName('20261220120500_create_users.php'));
    }

    public function testFileAndClassNameValidation(): void
    {
        self::assertTrue(Util::isValidMigrationFileName('20261220120500_create_users.php'));
        self::assertTrue(Util::isValidMigrationFileName('20261220120500.php'));
        self::assertFalse(Util::isValidMigrationFileName('create_users.php'));
        self::assertTrue(Util::isValidSeedFileName('UserSeeder.php'));
        self::assertFalse(Util::isValidSeedFileName('user_seeder.php'));
        self::assertTrue(Util::isValidPhinxClassName('CreateUsers'));
        self::assertFalse(Util::isValidPhinxClassName('create_users'));
    }

    public function testTimestampFormat(): void
    {
        self::assertMatchesRegularExpression('/^\d{14}$/', Util::getCurrentTimestamp());
    }

    public function testVersionOrderConstants(): void
    {
        self::assertSame('creation', Config::VERSION_ORDER_CREATION_TIME);
        self::assertSame('execution', Config::VERSION_ORDER_EXECUTION_TIME);
    }
}
