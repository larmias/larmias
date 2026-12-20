<?php

declare(strict_types=1);

namespace LarmiasTest\DatabaseMigration;

use Larmias\Database\Migration\Console\Command\BreakpointCommand;
use Larmias\Database\Migration\Console\Command\CreateCommand;
use Larmias\Database\Migration\Console\Command\InitCommand;
use Larmias\Database\Migration\Console\Command\RollbackCommand;
use Larmias\Database\Migration\Console\Command\RunCommand;
use Larmias\Database\Migration\Console\Command\SeedCreateCommand;
use Larmias\Database\Migration\Console\Command\SeedRunCommand;
use Larmias\Database\Migration\Console\Command\StatusCommand;
use Larmias\Database\Migration\Console\Command\TestCommand;
use Larmias\Database\Migration\Providers\MigrationServiceProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ProviderTest extends TestCase
{
    public function testProviderAndCommandsAreDiscovered(): void
    {
        $providers = $this->extractClasses($this->app()->getServiceConfig('providers'));
        self::assertContains(MigrationServiceProvider::class, $providers);

        $commands = $this->extractClasses($this->app()->getServiceConfig('commands'));
        foreach ([
            InitCommand::class,
            CreateCommand::class,
            RunCommand::class,
            RollbackCommand::class,
            StatusCommand::class,
            BreakpointCommand::class,
            TestCommand::class,
            SeedCreateCommand::class,
            SeedRunCommand::class,
        ] as $class) {
            self::assertContains($class, $commands);
        }
    }

    public function testPublishConfigTemplateExists(): void
    {
        self::assertFileExists(dirname(__DIR__, 2) . '/src/database-migration/publish/migration.php');
    }

    /**
     * @param array<int|string, mixed> $items
     * @return array<int, string>
     */
    private function extractClasses(array $items): array
    {
        $classes = [];
        foreach ($items as $item) {
            if (is_string($item)) {
                $classes[] = $item;
            } elseif (is_array($item) && isset($item['class']) && is_string($item['class'])) {
                $classes[] = $item['class'];
            }
        }

        return $classes;
    }
}
