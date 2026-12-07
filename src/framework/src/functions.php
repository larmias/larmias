<?php

declare(strict_types=1);

namespace Larmias\Framework;

use Larmias\Engine\Contracts\KernelInterface;
use Larmias\Contracts\StdoutLoggerInterface;
use Larmias\Contracts\ApplicationInterface;
use Larmias\Engine\Constants;
use Larmias\Engine\EngineConfig;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\WorkerConfig;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Support\Helper;
use RuntimeException;
use Throwable;
use function Larmias\Support\invoke;
use function Larmias\Support\make;
use function Larmias\Support\throw_unless;

/**
 * 在引擎容器中运行回调
 * @param callable $callback
 * @param array $config
 * @return void
 * @throws Throwable
 */
function run(callable $callback, array $config = []): void
{
    $app = app();
    if (method_exists($app, 'getEngineConfig')) {
        $engineConfig = $app->getEngineConfig();
        $config = array_merge($engineConfig, $config);
        $config['settings'] = array_merge($engineConfig['settings'] ?? [], $config['settings'] ?? []);
    }
    throw_unless(isset($config['driver']), RuntimeException::class, 'config not set driver.');
    $settings = $config['settings'] ?? [];
    $settings['mode'] = Constants::MODE_WORKER;

    $runtimePath = $app->getRuntimePath() ?: sys_get_temp_dir();
    $startFile = str_replace(DIRECTORY_SEPARATOR, '_', Helper::getStartFile());
    if (empty($settings[Constants::OPTION_PID_FILE])) {
        $settings[Constants::OPTION_PID_FILE] = $runtimePath . DIRECTORY_SEPARATOR . $startFile . '.pid';
    }

    if (empty($settings[Constants::OPTION_LOG_FILE])) {
        $settings[Constants::OPTION_LOG_FILE] = $runtimePath . DIRECTORY_SEPARATOR . $startFile . '.log';
    }

    /** @var KernelInterface $kernel */
    $kernel = make(KernelInterface::class);
    $kernel->setConfig(EngineConfig::build([
        'driver' => $config['driver'],
        'settings' => $settings,
    ]));

    $kernel->addWorker(WorkerConfig::build([
        'name' => $config['main_process_name'] ?? 'MainProcess',
        'type' => WorkerType::WORKER_PROCESS,
        'callbacks' => [
            Event::ON_WORKER_START => function ($worker) use ($callback, $kernel) {
                invoke($callback, [$worker, $kernel]);
            },
        ]
    ]));
    $kernel->run();
}

/**
 * 获取app实例对象
 * @return ApplicationInterface
 */
function app(): ApplicationInterface
{
    /** @var ApplicationInterface $app */
    $app = make(ApplicationInterface::class);
    return $app;
}

/**
 * 获取控制台输出实例
 * @return StdoutLoggerInterface
 */
function console(): StdoutLoggerInterface
{
    /** @var StdoutLoggerInterface $console */
    $console = make(StdoutLoggerInterface::class);
    return $console;
}