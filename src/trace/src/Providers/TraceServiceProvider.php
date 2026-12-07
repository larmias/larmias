<?php

declare(strict_types=1);

namespace Larmias\Trace\Providers;

use Larmias\Trace\Contracts\TraceContextInterface;
use Larmias\Trace\Contracts\TraceInterface;
use Larmias\Trace\Trace;
use Larmias\Trace\TraceContext;
use Larmias\Framework\ServiceProvider;
use Throwable;

class TraceServiceProvider extends ServiceProvider
{
    /**
     * @return void
     * @throws Throwable
     */
    public function register(): void
    {
        $this->container->bindIf([
            TraceInterface::class => Trace::class,
            TraceContextInterface::class => TraceContext::class,
        ]);
    }

    /**
     * @return void
     * @throws Throwable
     */
    public function boot(): void
    {
        $this->publishes(static::class, [
            __DIR__ . '/../../publish/trace.php' => $this->app->getConfigPath() . DIRECTORY_SEPARATOR . 'trace.php',
        ]);

        $enabled = $this->config->get('trace.enabled', false);
        if (!$enabled) {
            return;
        }

        $this->listener($this->config->get('trace.listener', []));
    }
}