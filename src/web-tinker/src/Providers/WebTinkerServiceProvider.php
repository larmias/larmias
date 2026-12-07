<?php

declare(strict_types=1);

namespace Larmias\WebTinker\Providers;

use Larmias\Framework\ServiceProvider;
use Larmias\WebTinker\Listener\RegisterRoutesListener;
use Throwable;

class WebTinkerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->listener([
            RegisterRoutesListener::class,
        ]);
    }

    /**
     * @return void
     * @throws Throwable
     */
    public function boot(): void
    {
        $this->publishes(static::class, [
            __DIR__ . '/../../publish/web-tinker.php' => $this->app->getConfigPath() . DIRECTORY_SEPARATOR . 'web-tinker.php',
        ]);
    }
}