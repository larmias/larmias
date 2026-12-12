<?php

declare(strict_types=1);

namespace Larmias\Testing;

use Larmias\Contracts\ApplicationInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Engine\Constants;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\Contracts\KernelInterface;
use Larmias\Engine\EngineConfig;
use Larmias\Engine\Swoole\Driver as SwooleDriver;
use Larmias\Engine\WorkerMan\Driver as WorkerManDriver;
use Larmias\Engine\WorkerMan\Process as WorkerManProcess;
use Larmias\Engine\WorkerMan\Worker as WorkerManWorker;
use PHPUnit\TextUI\Application;
use RuntimeException;
use Throwable;

use function array_keys;
use function array_merge;
use function getenv;
use function implode;
use function is_a;
use function is_file;
use function is_string;

class Engine
{
    /**
     * 支持的测试引擎.
     */
    public const ENGINES = [
        'swoole' => SwooleDriver::class,
        'workerman' => WorkerManDriver::class,
    ];

    protected static ContainerInterface $container;

    protected static array $config = [];

    /**
     * 当前使用的引擎名，none 表示不启动引擎.
     */
    protected static ?string $engine = null;

    /**
     * @param array $config 测试入口传入的覆盖配置，支持 engine/driver 键
     * @throws Throwable
     */
    public static function run(ContainerInterface $container, array $config = []): int
    {
        $exitCode = 0;
        static::$container = $container;

        $engine = $config['engine'] ?? (getenv('LARMIAS_TEST_ENGINE') ?: null);
        unset($config['engine']);

        if ($engine === 'none') {
            return static::runWithoutEngine();
        }

        if ($engine !== null && $engine !== '') {
            if (! isset(static::ENGINES[$engine])) {
                throw new RuntimeException('Unsupported test engine: ' . $engine . '. Supported: ' . implode(', ', static::engines()));
            }
            if (! isset($config['driver'])) {
                $config['driver'] = static::ENGINES[$engine];
            }
        }

        static::$engine = ($engine === null || $engine === '') ? null : (string) $engine;
        static::setConfig(array_merge(static::$config, $config));

        $config = static::getEngineConfig();
        if (! isset($config['driver'])) {
            throw new RuntimeException('config not set driver.');
        }

        // 只传了 driver（例如 --driver=... 或 engine.php 配置）时，引擎名要按 driver 推断
        $driver = $config['driver'];
        if (static::$engine === null && is_string($driver)) {
            foreach (static::ENGINES as $name => $class) {
                if ($driver === $class) {
                    static::$engine = $name;
                    break;
                }
            }
        }

        $isWorkerMan = static::$engine === 'workerman'
            || (static::$engine === null && is_string($driver) && is_a($driver, WorkerManDriver::class, true));
        // 测试统一使用单进程：不启动 Master/Worker 多进程结构，直接在当前进程初始化一个 Worker
        $config['settings']['mode'] = Constants::MODE_BASE;
        $config['workers'] = [
            [
                'name' => 'TestingProcess',
                'type' => WorkerType::WORKER_PROCESS,
                'callbacks' => [
                    Event::ON_WORKER_START => function () use (&$exitCode) {
                        try {
                            $app = new Application();
                            $exitCode = $app->run($_SERVER['argv']);
                        } catch (Throwable $e) {
                            if ($e->getMessage() === 'swoole exit') {
                                return;
                            }
                            throw $e;
                        } finally {
                            // 测试进程内 TimerInterface 可能未绑定（如 --group 过滤后无定时器用例），
                            // 此时通过 facade 调用 clear() 会因找不到实现而抛错，导致测试进程异常退出。
                            $testContainer = static::$container;
                            if ($testContainer->has(TimerInterface::class)) {
                                $testContainer->get(TimerInterface::class)->clear();
                            }
                        }
                    },
                ],
            ],
        ];
        /** @var KernelInterface $kernel */
        $kernel = $container->get(KernelInterface::class);
        $kernel->setConfig(EngineConfig::build($config));

        if (method_exists($kernel, 'initWorkers')) {
            $kernel->initWorkers();
        }

        $workers = $kernel->getWorkers();
        $worker = reset($workers);
        if (! $worker) {
            throw new RuntimeException('No testing worker initialized.');
        }

        // Workerman 单进程下没有 Worker::runAll()，需手动初始化全局事件循环
        if ($isWorkerMan && $worker instanceof WorkerManProcess) {
            WorkerManWorker::initWorker($worker);
        }

        $worker->run(0);
        $worker->stop();

        return $exitCode;
    }

    public static function runWithoutEngine(): int
    {
        static::$engine = 'none';
        return (new Application())->run($_SERVER['argv']);
    }

    /**
     * 可用引擎列表.
     */
    public static function engines(): array
    {
        return array_keys(static::ENGINES);
    }

    /**
     * 当前引擎名；未显式指定时根据 driver 推断.
     */
    public static function name(): ?string
    {
        if (static::$engine !== null) {
            return static::$engine;
        }

        if (! isset(static::$container) || ! static::$container->has(ApplicationInterface::class)) {
            return null;
        }

        $driver = static::getEngineConfig()['driver'] ?? null;
        foreach (static::ENGINES as $name => $class) {
            if ($driver === $class) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @throws Throwable
     */
    public static function getEngineConfig(): array
    {
        $config = static::$config;
        $app = static::$container->has(ApplicationInterface::class) ? static::$container->get(ApplicationInterface::class) : null;
        if (! $app) {
            return $config;
        }

        if (method_exists($app, 'getEngineConfig')) {
            return array_merge($app->getEngineConfig(), $config);
        }

        $file = static::$container->get(ApplicationInterface::class)->getConfigPath() . DIRECTORY_SEPARATOR . 'engine.php';
        if (is_file($file)) {
            $config = array_merge(require $file, $config);
        }

        return $config;
    }

    public static function setConfig(array $config): void
    {
        static::$config = $config;
    }
}