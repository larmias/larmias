<?php

declare(strict_types=1);

namespace Larmias\Database\Migration\Providers;

use Larmias\Database\Migration\Console\Command\BreakpointCommand;
use Larmias\Database\Migration\Console\Command\CreateCommand;
use Larmias\Database\Migration\Console\Command\InitCommand;
use Larmias\Database\Migration\Console\Command\RollbackCommand;
use Larmias\Database\Migration\Console\Command\RunCommand;
use Larmias\Database\Migration\Console\Command\SeedCreateCommand;
use Larmias\Database\Migration\Console\Command\SeedRunCommand;
use Larmias\Database\Migration\Console\Command\StatusCommand;
use Larmias\Database\Migration\Console\Command\TestCommand;
use Larmias\Framework\ServiceProvider;
use Throwable;

class MigrationServiceProvider extends ServiceProvider
{
    /**
     * @throws Throwable
     */
    public function boot(): void
    {
        $this->publishes(static::class, [
            __DIR__ . '/../../publish/migration.php' => $this->app->getConfigPath() . DIRECTORY_SEPARATOR . 'migration.php',
        ]);

        $this->commands([
            InitCommand::class,
            CreateCommand::class,
            RunCommand::class,
            RollbackCommand::class,
            StatusCommand::class,
            BreakpointCommand::class,
            TestCommand::class,
            SeedCreateCommand::class,
            SeedRunCommand::class,
        ]);
    }
}
