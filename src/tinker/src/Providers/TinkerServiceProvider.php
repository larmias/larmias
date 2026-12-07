<?php

declare(strict_types=1);

namespace Larmias\Tinker\Providers;

use Larmias\Framework\ServiceProvider;
use Larmias\Tinker\Commands\TinkerCommand;
use Throwable;

class TinkerServiceProvider extends ServiceProvider
{
    /**
     * @return void
     */
    public function register(): void
    {
    }

    /**
     * @throws Throwable
     */
    public function boot(): void
    {
        $this->commands(TinkerCommand::class);
        $this->publishes(__CLASS__, [
            __DIR__ . '/../../publish/tinker.php' => $this->app->getConfigPath() . DIRECTORY_SEPARATOR . 'tinker.php',
        ]);
    }
}