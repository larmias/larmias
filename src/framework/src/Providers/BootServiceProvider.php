<?php

declare(strict_types=1);

namespace Larmias\Framework\Providers;

use Larmias\Contracts\ServiceDiscoverInterface;
use Larmias\Event\ListenerProviderFactory;
use Larmias\Framework\Commands\Reload;
use Larmias\Framework\Commands\Start;
use Larmias\Framework\Commands\Stop;
use Larmias\Framework\Commands\VendorPublish;
use Larmias\Framework\ServiceProvider;
use Psr\EventDispatcher\ListenerProviderInterface;
use Throwable;
use function is_int;
use function is_string;

class BootServiceProvider extends ServiceProvider
{
    /**
     * @return void
     * @throws Throwable
     */
    public function register(): void
    {
        $this->commands([
            Start::class,
            Stop::class,
            Reload::class,
            VendorPublish::class,
        ]);

        if (method_exists($this->app, 'getDiscoverConfig')) {
            $annotationHandlers = $this->app->getDiscoverConfig(ServiceDiscoverInterface::SERVICE_ANNOTATION_HANDLER, []);
            foreach ($annotationHandlers as $item) {
                ['class' => $class, 'args' => $args] = $item;
                $this->addAnnotationHandler($args['annotations'], $class);
            }
        }
    }

    /**
     * @return void
     * @throws Throwable
     */
    public function boot(): void
    {
        $this->publishes(static::class, [
            __DIR__ . '/../../publish/app.php' => $this->app->getConfigPath() . DIRECTORY_SEPARATOR . 'app.php',
            __DIR__ . '/../../publish/process.php' => $this->app->getConfigPath() . DIRECTORY_SEPARATOR . 'process.php',
        ]);

        $this->registerListener();
    }

    /**
     * @return void
     * @throws Throwable
     */
    protected function registerListener(): void
    {
        $listeners = $this->config->get('listeners', []);

        if (method_exists($this->app, 'getServiceConfig')) {
            $listeners = array_merge($listeners, $this->app->getServiceConfig('listeners'));
        }

        $provider = $this->app->getContainer()->get(ListenerProviderInterface::class);
        foreach ($listeners as $listener => $priority) {
            if (is_int($listener)) {
                $listener = $priority;
                $priority = 1;
            }
            if (is_string($listener)) {
                ListenerProviderFactory::register($provider, $this->app->getContainer(), $listener, $priority);
            }
        }
    }
}