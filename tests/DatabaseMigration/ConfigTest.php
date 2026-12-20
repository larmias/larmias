<?php

declare(strict_types=1);

namespace LarmiasTest\DatabaseMigration;

use InvalidArgumentException;
use Larmias\Database\Migration\Config\Config;
use Larmias\Database\Migration\Config\FeatureFlags;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function is_dir;
use function mkdir;
use function random_bytes;
use function rmdir;
use function scandir;
use function str_replace;
use function sys_get_temp_dir;
use function unlink;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ConfigTest extends TestCase
{
    private string $basePath;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/larmias_migration_config_' . bin2hex(random_bytes(4));
        if (! is_dir($this->basePath)) {
            mkdir($this->basePath, 0777, true);
        }
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->basePath);
    }

    public function testMysqlOptionsMapping(): void
    {
        $config = new Config([], $this->databaseConfig([
            'mysql' => [
                'type' => 'mysql',
                'host' => '127.0.0.1',
                'port' => 3306,
                'database' => 'app',
                'username' => 'root',
                'password' => 'secret',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => 'pre_',
                'options' => [1 => 2],
            ],
        ], 'mysql'), $this->basePath);

        self::assertSame('mysql', $config->getDefaultEnvironment());
        $env = $config->getEnvironment('mysql');
        self::assertNotNull($env);
        self::assertSame('mysql', $env['adapter']);
        self::assertSame('app', $env['name']);
        self::assertSame('127.0.0.1', $env['host']);
        self::assertSame(3306, $env['port']);
        self::assertSame('root', $env['user']);
        self::assertSame('secret', $env['pass']);
        self::assertSame('utf8mb4', $env['charset']);
        self::assertSame('utf8mb4_unicode_ci', $env['collation']);
        self::assertSame('pre_', $env['table_prefix']);
        self::assertSame('pre_migrations', $env['migration_table']);
        self::assertSame('mysql:host=127.0.0.1;port=3306;dbname=app;charset=utf8mb4', $env['dsn']);
    }

    public function testPgsqlOptionsMapping(): void
    {
        $config = new Config([], $this->databaseConfig([
            'pgsql' => [
                'type' => 'pgsql',
                'host' => '127.0.0.1',
                'port' => 5432,
                'database' => 'postgres',
                'username' => 'postgres',
                'password' => '',
                'charset' => 'utf8',
                'schema' => 'public',
                'prefix' => '',
            ],
        ], 'pgsql'), $this->basePath);

        $env = $config->getEnvironment('pgsql');
        self::assertNotNull($env);
        self::assertSame('pgsql', $env['adapter']);
        self::assertSame('postgres', $env['name']);
        self::assertSame('public', $env['schema']);
        self::assertArrayNotHasKey('table_prefix', $env);
        self::assertSame('migrations', $env['migration_table']);
        self::assertStringStartsWith('pgsql:', $env['dsn']);
    }

    public function testPgsqlTypeAliasesAreNormalized(): void
    {
        foreach (['postgres', 'postgresql', 'POSTGRES'] as $index => $alias) {
            $config = new Config([], $this->databaseConfig([
                'pgsql_alias_' . $index => [
                    'type' => $alias,
                    'host' => 'db',
                    'port' => 5432,
                    'database' => 'postgres',
                    'username' => 'postgres',
                    'password' => '',
                ],
            ], 'pgsql_alias_' . $index), $this->basePath);

            $env = $config->getEnvironment('pgsql_alias_' . $index);
            self::assertNotNull($env);
            self::assertSame('pgsql', $env['adapter']);
            self::assertSame('public', $env['schema']);
            self::assertStringStartsWith('pgsql:', $env['dsn']);
        }
    }

    public function testPgsqlDefaultSchema(): void
    {
        $config = new Config([], $this->databaseConfig([
            'pgsql' => [
                'type' => 'pgsql',
                'host' => 'db',
                'port' => 5432,
                'database' => 'postgres',
                'username' => 'postgres',
                'password' => '',
            ],
        ], 'pgsql'), $this->basePath);

        $env = $config->getEnvironment('pgsql');
        self::assertNotNull($env);
        self::assertSame('public', $env['schema']);
    }

    public function testSqliteMemoryMapping(): void
    {
        $config = new Config([], $this->databaseConfig([
            'sqlite' => [
                'type' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
        ], 'sqlite'), $this->basePath);

        $env = $config->getEnvironment('sqlite');
        self::assertNotNull($env);
        self::assertSame('sqlite', $env['adapter']);
        self::assertSame(':memory:', $env['name']);
        self::assertSame('sqlite::memory:', $env['dsn']);
    }

    public function testSqliteRelativePathResolvedAgainstBasePath(): void
    {
        $config = new Config([], $this->databaseConfig([
            'sqlite' => [
                'type' => 'sqlite',
                'database' => 'storage/app.sqlite',
            ],
        ], 'sqlite'), $this->basePath);

        $expected = str_replace('\\', '/', $this->basePath) . '/storage/app.sqlite';
        $env = $config->getEnvironment('sqlite');
        self::assertNotNull($env);
        self::assertSame($expected, $env['name']);
        self::assertSame('sqlite:' . $expected, $env['dsn']);
    }

    public function testSqliteAbsolutePathKeptAsIs(): void
    {
        $absolute = str_replace('\\', '/', $this->basePath) . '/db/custom.db';
        $config = new Config([], $this->databaseConfig([
            'sqlite' => [
                'type' => 'sqlite',
                'database' => $absolute,
            ],
        ], 'sqlite'), $this->basePath);

        $env = $config->getEnvironment('sqlite');
        self::assertNotNull($env);
        self::assertSame($absolute, $env['name']);
        self::assertSame('sqlite:' . $absolute, $env['dsn']);
    }

    public function testFeatureFlagsResetBetweenConfigInstances(): void
    {
        $database = $this->databaseConfig([
            'sqlite' => ['type' => 'sqlite', 'database' => ':memory:'],
        ], 'sqlite');

        new Config(['feature_flags' => ['unsigned_primary_keys' => false]], $database, $this->basePath);
        self::assertFalse(FeatureFlags::$unsignedPrimaryKeys);

        new Config([], $database, $this->basePath);
        self::assertTrue(FeatureFlags::$unsignedPrimaryKeys);
    }

    public function testMigrationEnvironmentVariableOverridesDefault(): void
    {
        $old = getenv('MIGRATION_ENVIRONMENT');
        putenv('MIGRATION_ENVIRONMENT=sqlite');
        try {
            $config = new Config([], $this->databaseConfig([
                'mysql' => ['type' => 'mysql', 'host' => '127.0.0.1', 'database' => 'app', 'username' => 'root', 'password' => ''],
                'sqlite' => ['type' => 'sqlite', 'database' => ':memory:'],
            ], 'mysql'), $this->basePath);

            self::assertSame('sqlite', $config->getDefaultEnvironment());
        } finally {
            if ($old === false) {
                putenv('MIGRATION_ENVIRONMENT');
            } else {
                putenv('MIGRATION_ENVIRONMENT=' . $old);
            }
        }
    }

    public function testTablePrefixExplicitEmptyDisablesConnectionPrefix(): void
    {
        $config = new Config([
            'table_prefix' => '',
        ], $this->databaseConfig([
            'mysql' => [
                'type' => 'mysql',
                'host' => '127.0.0.1',
                'port' => 3306,
                'database' => 'app',
                'username' => 'root',
                'password' => '',
                'prefix' => 'pre_',
            ],
        ], 'mysql'), $this->basePath);

        $env = $config->getEnvironment('mysql');
        self::assertNotNull($env);
        self::assertArrayNotHasKey('table_prefix', $env);
        self::assertSame('migrations', $env['migration_table']);
    }

    public function testMigrationTablePrefixOverridesConnectionPrefix(): void
    {
        $config = new Config([
            'table_prefix' => 'mig_',
            'version_table' => 'schema_versions',
        ], $this->databaseConfig([
            'mysql' => [
                'type' => 'mysql',
                'host' => '127.0.0.1',
                'database' => 'app',
                'username' => 'root',
                'password' => '',
                'prefix' => 'pre_',
            ],
        ], 'mysql'), $this->basePath);

        $env = $config->getEnvironment('mysql');
        self::assertNotNull($env);
        self::assertSame('mig_', $env['table_prefix']);
        self::assertSame('mig_schema_versions', $env['migration_table']);
        self::assertSame('schema_versions', $config['environments']['default_migration_table']);
    }

    public function testUnknownTypeThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('暂不支持 mongodb');

        new Config([], $this->databaseConfig([
            'mongo' => [
                'type' => 'mongodb',
                'database' => 'app',
            ],
        ], 'mongo'), $this->basePath);
    }

    public function testNoConnectionThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Config([], ['default' => 'mysql', 'connections' => []], $this->basePath);
    }

    public function testDefaultConnectionSelection(): void
    {
        $database = $this->databaseConfig([
            'mysql' => [
                'type' => 'mysql',
                'host' => '127.0.0.1',
                'database' => 'app',
                'username' => 'root',
                'password' => '',
            ],
            'sqlite' => [
                'type' => 'sqlite',
                'database' => ':memory:',
            ],
        ], 'mysql');

        $config = new Config(['connection' => 'sqlite'], $database, $this->basePath);
        self::assertSame('sqlite', $config->getDefaultEnvironment());
        self::assertTrue($config->hasEnvironment('mysql'));
        self::assertTrue($config->hasEnvironment('sqlite'));
    }

    public function testDefaultConfigFallbacks(): void
    {
        $config = new Config([], $this->databaseConfig([
            'sqlite' => [
                'type' => 'sqlite',
                'database' => ':memory:',
            ],
        ], 'sqlite'), $this->basePath);

        self::assertSame('creation', $config->getVersionOrder());
        self::assertSame(Config::TEMPLATE_STYLE_UP_DOWN, $config->getTemplateStyle());
        self::assertSame('migrations', $config->getEnvironment('sqlite')['migration_table']);
        self::assertSame('migrations', $config['environments']['default_migration_table']);
        self::assertSame('Larmias\Database\Migration\Migration\AbstractMigration', $config->getMigrationBaseClassName(false));
        self::assertSame('AbstractMigration', $config->getMigrationBaseClassName());
        self::assertSame('Larmias\Database\Migration\Seed\AbstractSeed', $config->getSeedBaseClassName(false));
        self::assertSame('AbstractSeed', $config->getSeedBaseClassName());
    }

    public function testVersionOrderAndTemplateOverride(): void
    {
        $config = new Config([
            'version_order' => 'execution',
            'template' => 'change',
        ], $this->databaseConfig([
            'sqlite' => ['type' => 'sqlite', 'database' => ':memory:'],
        ], 'sqlite'), $this->basePath);

        self::assertSame('execution', $config->getVersionOrder());
        self::assertFalse($config->isVersionOrderCreationTime());
        self::assertSame('change', $config->getTemplateStyle());
    }

    public function testDefaultPathsAndNamespace(): void
    {
        $config = new Config([], $this->databaseConfig([
            'sqlite' => ['type' => 'sqlite', 'database' => ':memory:'],
        ], 'sqlite'), $this->basePath);

        $migrations = $config->getMigrationPaths();
        $seeds = $config->getSeedPaths();
        $expectedMigrations = str_replace('\\', '/', $this->basePath) . '/database/migrations';
        $expectedSeeds = str_replace('\\', '/', $this->basePath) . '/database/seeds';

        self::assertSame(['Database\Migrations' => $expectedMigrations], $migrations);
        self::assertSame(['Database\Migrations' => $expectedSeeds], $seeds);
    }

    public function testCustomPathsAndNamespaceLookup(): void
    {
        $customDir = $this->basePath . '/custom_migrations';
        mkdir($customDir, 0777, true);

        $config = new Config([
            'migration_paths' => [$customDir],
            'seed_paths' => ['App\Seeds' => 'custom_seeds'],
            'namespace' => 'App\Migrations',
        ], $this->databaseConfig([
            'sqlite' => ['type' => 'sqlite', 'database' => ':memory:'],
        ], 'sqlite'), $this->basePath);

        $migrations = $config->getMigrationPaths();
        self::assertArrayHasKey('App\Migrations', $migrations);
        self::assertSame($config->getMigrationNamespaceByPath($customDir), 'App\Migrations');

        $seeds = $config->getSeedPaths();
        self::assertArrayHasKey('App\Seeds', $seeds);
        self::assertStringEndsWith('/custom_seeds', $seeds['App\Seeds']);
    }

    public function testCustomDsnIsUsed(): void
    {
        $config = new Config([], $this->databaseConfig([
            'mysql' => [
                'type' => 'mysql',
                'host' => 'ignored',
                'database' => 'ignored',
                'dsn' => 'mysql:unix_socket=/tmp/mysql.sock;dbname=custom',
                'username' => 'u',
                'password' => 'p',
            ],
        ], 'mysql'), $this->basePath);

        $env = $config->getEnvironment('mysql');
        self::assertNotNull($env);
        self::assertSame('mysql:unix_socket=/tmp/mysql.sock;dbname=custom', $env['dsn']);
    }

    /**
     * @param array<string, array<string, mixed>> $connections
     * @return array<string, mixed>
     */
    private function databaseConfig(array $connections, string $default): array
    {
        return [
            'default' => $default,
            'connections' => $connections,
        ];
    }

    private function removeDirectory(string $dir): void
    {
        if ($dir === '' || ! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
