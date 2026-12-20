<?php

declare(strict_types=1);

namespace LarmiasTest\DatabaseMigration;

use Larmias\Contracts\ConfigInterface;
use Larmias\Database\Migration\Console\Command\AbstractCommand;
use LarmiasTest\TestCase as BaseTestCase;
use Symfony\Component\Console\Tester\CommandTester;

use function bin2hex;
use function is_dir;
use function mkdir;
use function random_bytes;
use function rmdir;
use function scandir;
use function sys_get_temp_dir;
use function unlink;

abstract class TestCase extends BaseTestCase
{
    protected string $tempDir = '';

    /**
     * @var array<string, mixed>
     */
    protected array $originalMigration = [];

    /**
     * @var array<string, mixed>
     */
    protected array $originalDatabase = [];

    protected bool $hadMigration = false;

    protected bool $hadDatabase = false;

    protected function setUp(): void
    {
        parent::setUp();

        /** @var ConfigInterface $config */
        $config = $this->container()->get(ConfigInterface::class);
        $this->hadMigration = $config->has('migration');
        $this->hadDatabase = $config->has('database');
        $migration = $config->get('migration', []);
        $database = $config->get('database', []);
        $this->originalMigration = is_array($migration) ? $migration : [];
        $this->originalDatabase = is_array($database) ? $database : [];

        $this->tempDir = sys_get_temp_dir() . '/larmias_migration_' . bin2hex(random_bytes(4));
        if (! is_dir($this->tempDir)) {
            mkdir($this->tempDir, 0777, true);
        }
    }

    protected function tearDown(): void
    {
        /** @var ConfigInterface $config */
        $config = $this->container()->get(ConfigInterface::class);
        $config->set('migration', $this->hadMigration ? $this->originalMigration : null);
        $config->set('database', $this->hadDatabase ? $this->originalDatabase : null);

        $this->removeDirectory($this->tempDir);

        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $migration
     * @param array<string, mixed> $database
     */
    protected function useMigrationConfig(array $migration, array $database): void
    {
        /** @var ConfigInterface $config */
        $config = $this->container()->get(ConfigInterface::class);
        $config->set('migration', $migration);
        $config->set('database', $database);
    }

    /**
     * @param class-string<AbstractCommand> $class
     * @param array<string, mixed> $input
     * @return array{0: int, 1: string}
     */
    protected function runCommand(string $class, array $input = [], array $options = []): array
    {
        $command = new $class();
        $command->setContainer($this->container());
        $tester = new CommandTester($command);
        $code = $tester->execute($input, $options);

        return [$code, $tester->getDisplay()];
    }

    /**
     * Run a command with stdout and stderr captured separately.
     *
     * @param class-string<AbstractCommand> $class
     * @param array<string, mixed> $input
     * @return array{0: int, 1: string, 2: string}
     */
    protected function runCommandWithStderr(string $class, array $input = []): array
    {
        $command = new $class();
        $command->setContainer($this->container());
        $tester = new CommandTester($command);
        $code = $tester->execute($input, ['capture_stderr_separately' => true]);

        return [$code, $tester->getDisplay(), $tester->getErrorOutput()];
    }

    protected function useSqliteConfig(string $path = '', string $prefix = '', string $versionOrder = 'creation'): string
    {
        $file = $path !== '' ? $path : str_replace('\\', '/', $this->tempDir) . '/database.sqlite';

        $migration = [
            'connection' => 'sqlite',
            'migration_paths' => [$this->tempDir . '/database/migrations'],
            'seed_paths' => [$this->tempDir . '/database/seeds'],
            'namespace' => 'Database\Migrations',
            'version_table' => 'migrations',
            'template' => 'up_down',
            'version_order' => $versionOrder,
            'table_prefix' => null,
        ];
        $database = [
            'default' => 'sqlite',
            'connections' => [
                'sqlite' => [
                    'type' => 'sqlite',
                    'database' => $file,
                    'prefix' => $prefix,
                ],
            ],
        ];
        $this->useMigrationConfig($migration, $database);

        return $file;
    }

    protected function removeDirectory(string $dir): void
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
