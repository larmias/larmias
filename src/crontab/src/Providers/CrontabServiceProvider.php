<?php

declare(strict_types=1);

namespace Larmias\Crontab\Providers;

use Larmias\Contracts\LoggerInterface;
use Larmias\Crontab\Contracts\ExecutorInterface;
use Larmias\Crontab\Contracts\ParserInterface;
use Larmias\Crontab\Contracts\SchedulerInterface;
use Larmias\Crontab\Executor\WorkerExecutor;
use Larmias\Crontab\Parser;
use Larmias\Crontab\Process\CrontabProcess;
use Larmias\Crontab\Scheduler;
use Larmias\Framework\ServiceProvider;
use Throwable;

use function is_array;

class CrontabServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->container->bindIf([
            ParserInterface::class => Parser::class,
            SchedulerInterface::class => Scheduler::class,
            ExecutorInterface::class => WorkerExecutor::class,
        ]);
    }

    /**
     * @throws Throwable
     */
    public function boot(): void
    {
        $this->publishes(static::class, [
            __DIR__ . '/../../publish/crontab.php' => $this->app->getConfigPath() . DIRECTORY_SEPARATOR . 'crontab.php',
        ]);

        $crontab = $this->config->get('crontab');
        if (! is_array($crontab)) {
            if ($this->container->has(LoggerInterface::class)) {
                $this->container->get(LoggerInterface::class)->warning(
                    'Crontab config is missing, publish config/crontab.php to enable scheduled tasks.'
                );
            }
            return;
        }

        if ($crontab['enable'] ?? true) {
            $this->addProcess(CrontabProcess::class, 'crontab', 1, ['timespan' => 1000]);
        }
    }
}
