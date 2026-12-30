<?php

declare(strict_types=1);

namespace Larmias\Framework;

use Larmias\Collection\Arr;
use Larmias\Config\Config;
use Larmias\Contracts\ApplicationInterface;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ConsoleInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\DotEnvInterface;
use Larmias\Contracts\ServiceProviderDependInterface;
use Larmias\Contracts\ServiceProviderInterface;
use Larmias\Contracts\StdoutLoggerInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Contracts\VendorPublishInterface;
use Larmias\Engine\Constants;
use Larmias\Engine\Contracts\KernelInterface;
use Larmias\Engine\Coroutine\ChannelFactory;
use Larmias\Engine\Kernel;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\Support\EventBuilder;
use Larmias\Engine\Sync\Driver as SyncDriver;
use Larmias\Env\DotEnv;
use Larmias\Event\EventDispatcherFactory;
use Larmias\Event\ListenerProviderFactory;
use Larmias\Command\Application as ConsoleApplication;
use Larmias\Contracts\ServiceDiscoverInterface;
use Larmias\Framework\Events\BootApplication;
use Larmias\Framework\Listeners\WorkerStartListener;
use Larmias\Framework\Logger\StdoutLogger;
use Larmias\Stringable\Str;
use Larmias\Support\FileSystem\Finder;
use Larmias\Support\Helper;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
use Closure;
use RuntimeException;
use SplQueue;
use Throwable;
use function Larmias\Support\class_basename;
use function Larmias\Support\get_cpu_num;
use function Larmias\Support\is_empty;
use function rtrim;
use function dirname;
use function date_default_timezone_set;
use function is_file;
use function is_dir;
use function array_keys;
use function array_merge;
use function array_column;
use function is_object;

class Application implements ApplicationInterface
{
    /**
     * @var string
     */
    protected string $rootPath;

    /**
     * @var string
     */
    protected string $configExt = 'php';

    /**
     * @var string
     */
    protected string $configPath;

    /**
     * @var string
     */
    protected string $runtimePath;

    /**
     * @var ServiceProviderInterface[]|string[]
     */
    protected array $providers = [];

    /**
     * @var ConfigInterface
     */
    public readonly ConfigInterface $config;

    /**
     * @var ServiceDiscoverInterface
     */
    protected ServiceDiscoverInterface $serviceDiscover;

    /**
     * @var DotEnvInterface
     */
    protected DotEnvInterface $dotEnv;

    /**
     * @var array
     */
    protected array $discoverConfig = [];

    /**
     * @var bool
     */
    protected bool $isInitialize = false;

    /**
     * @var string
     */
    protected string $envFile = '';

    /**
     * @param ContainerInterface $container
     * @param string $rootPath
     */
    public function __construct(protected ContainerInterface $container, string $rootPath = '')
    {
        $realPath = $rootPath ?: realpath($rootPath);
        if ($rootPath || $realPath) {
            $this->rootPath = rtrim($rootPath ?: dirname($realPath), DIRECTORY_SEPARATOR);
            $this->configPath = $this->rootPath . DIRECTORY_SEPARATOR . 'config';
            $this->runtimePath = $this->rootPath . DIRECTORY_SEPARATOR . 'runtime';
        }
        $this->container->bindIf([
            ConsoleInterface::class => ConsoleApplication::class,
            StdoutLoggerInterface::class => StdoutLogger::class,
            ServiceDiscoverInterface::class => ServiceDiscover::class,
            KernelInterface::class => Kernel::class,
            DotEnvInterface::class => DotEnv::class,
            ConfigInterface::class => Config::class,
            VendorPublishInterface::class => VendorPublish::class,
            ListenerProviderInterface::class => function () {
                return ListenerProviderFactory::make($this->container, [
                    WorkerStartListener::class,
                ]);
            },
            EventDispatcherInterface::class => function () {
                return EventDispatcherFactory::make($this->container);
            },
        ]);
    }

    /**
     * 初始化
     * @throws Throwable
     */
    public function initialize(): ApplicationInterface
    {
        if ($this->isInitialize) {
            return $this;
        }
        $this->loadConfig();
        date_default_timezone_set($this->config->get('app.default_timezone', 'Asia/Shanghai'));
        $this->container->bind($this->config->get('dependencies', []));
        /** @var EventDispatcherInterface $eventDispatcher */
        $eventDispatcher = $this->container->get(EventDispatcherInterface::class);
        $this->boot();
        $eventDispatcher->dispatch(new BootApplication($this));
        $this->isInitialize = true;
        return $this;
    }

    /**
     * 加载环境变量配置
     * @return void
     */
    protected function loadEnv(): void
    {
        $file = $this->envFile ?: $this->getRootPath() . '/.env';
        $this->dotEnv = $this->container->make(DotEnvInterface::class);
        if (is_file($file)) {
            $this->envFile = $file;
            $this->dotEnv->load($file);
        }
    }

    /**
     * 加载配置
     * @return void
     * @throws Throwable
     */
    protected function loadConfig(): void
    {
        $configPath = $this->getConfigPath();
        if (!is_dir($configPath)) {
            return;
        }
        /** @var ConfigInterface $config */
        $config = $this->container->get(ConfigInterface::class);
        $this->config = $config;
        $files = Finder::create()->include($configPath)->includeExt($this->configExt)->depth(1)->files();
        foreach ($files as $file) {
            $this->config->load($file->getPath() . DIRECTORY_SEPARATOR . $file->getFilename());
        }
    }

    /**
     * 服务提供者注册启动
     * @return void
     * @throws Throwable
     */
    protected function boot(): void
    {
        $this->initBootProviders();
        $providers = $this->sortBootProviders();
        foreach ($providers as $provider) {
            $this->getServiceProvider($provider)->register();
        }
        $this->bindRuntimeFallbacks();
        foreach ($providers as $provider) {
            $this->getServiceProvider($provider)->boot();
        }
    }

    /**
     * 绑定非引擎运行时的最小运行时兜底（同步驱动）。
     *
     * 置于 Provider register 之后、boot 之前：引擎 Worker 与用户 Provider 的绑定优先，
     * 仅当完全没有实现时使用 Sync Driver，避免 CLI（迁移/插件命令等）解析连接池依赖失败。
     */
    protected function bindRuntimeFallbacks(): void
    {
        $driver = new SyncDriver();
        $bind = array_filter([
            TimerInterface::class => $driver->getTimerClass(),
            CoroutineInterface::class => $driver->getCoroutineClass(),
            ContextInterface::class => $driver->getContextClass(),
            ChannelFactoryInterface::class => ChannelFactory::class,
        ], static fn(mixed $item): bool => !is_empty($item));
        $this->container->bindIf($bind);

        if ($this->container->has(CoroutineInterface::class)) {
            Helper::setCoroutine($this->container->get(CoroutineInterface::class));
        }

        if (!ChannelFactory::isSupport() && ($channelClass = $driver->getChannelClass()) !== null) {
            ChannelFactory::setDriver($channelClass);
        }
    }

    /**
     * 注册boot服务提供者列表
     * @return void
     */
    public function initBootProviders(): void
    {
        $bootProviders = $this->getBootProviders();
        foreach ($bootProviders as $provider) {
            $this->register($provider);
        }
    }

    /**
     * @throws Throwable
     */
    public function sortBootProviders(): array
    {
        $providers = array_keys($this->providers);
        $graph = [];
        $inDegree = [];

        foreach ($providers as $provider) {
            $inDegree[$provider] = 0;
            $graph[$provider] = [];
            $service = $this->getServiceProvider($provider);
            $dependencies = [];
            if ($service instanceof ServiceProviderDependInterface) {
                $dependencies = $service->depend();
            }
            foreach ($dependencies as $depClass) {
                // 检查依赖是否存在
                if (!in_array($depClass, $providers)) {
                    throw new RuntimeException("Service provider [$provider] Dependency on non-existent providers: $depClass");
                }
                $graph[$depClass][] = $provider;
                $inDegree[$provider]++;
            }
        }

        $queue = new SplQueue();
        $sortedClasses = [];

        foreach ($inDegree as $class => $degree) {
            if ($degree === 0) {
                $queue->enqueue($class);
            }
        }

        while (!$queue->isEmpty()) {
            $class = $queue->dequeue();
            $sortedClasses[] = $class;

            foreach ($graph[$class] as $successor) {
                $inDegree[$successor]--;
                if ($inDegree[$successor] === 0) {
                    $queue->enqueue($successor);
                }
            }
        }

        // 检测循环依赖
        if (count($sortedClasses) !== count($providers)) {
            $missing = array_diff($providers, $sortedClasses);
            throw new RuntimeException("Circular dependency detected, unable to sort:" . implode(', ', $missing));
        }

        return $sortedClasses;
    }

    /**
     * 获取启动引导的服务提供者列表
     * @return array
     */
    public function getBootProviders(): array
    {
        $serviceProvider = $this->getServiceConfig(ServiceDiscoverInterface::SERVICE_PROVIDER);
        if (!empty($this->discoverConfig['providers'])) {
            $serviceProviderMap = array_column($this->discoverConfig['providers'], 'args', 'class');
        }

        $composerServiceProvider = [];
        foreach ($serviceProvider as $key => $item) {
            $isComposer = $serviceProviderMap[$item]['isComposer'] ?? false;
            if ($isComposer) {
                $composerServiceProvider[] = $item;
                unset($serviceProvider[$key]);
            }
        }

        return array_merge($composerServiceProvider, $this->config->get('app.providers', []), $serviceProvider);
    }

    /**
     * 注册服务提供者
     * @param string $provider
     * @param bool $force
     * @return ApplicationInterface
     */
    public function register(string $provider, bool $force = false): ApplicationInterface
    {
        if (isset($this->providers[$provider]) && !$force) {
            return $this;
        }

        $this->providers[$provider] = $provider;

        return $this;
    }

    /**
     * 获取服务提供者
     * @param string $provider
     * @return ServiceProviderInterface|null
     * @throws Throwable
     */
    public function getServiceProvider(string $provider): ?ServiceProviderInterface
    {
        if (!isset($this->providers[$provider])) {
            return null;
        }

        if (!is_object($this->providers[$provider])) {
            $this->providers[$provider] = $this->container->make($this->providers[$provider], [], true);
        }

        return $this->providers[$provider];
    }

    /**
     * @param Closure|null $handle
     * @return ApplicationInterface
     * @throws Throwable
     */
    public function discover(?Closure $handle = null): ApplicationInterface
    {
        $this->serviceDiscover = $this->container->get(ServiceDiscoverInterface::class);
        $this->loadEnv();
        $this->serviceDiscover->discover(function () use ($handle) {
            $this->discoverConfig = $this->serviceDiscover->services();
            /** @var ConsoleInterface $console */
            $console = $this->container->get(ConsoleInterface::class);
            $commands = $this->getServiceConfig(ServiceDiscoverInterface::SERVICE_COMMAND, true);
            foreach ($commands as $command) {
                $console->addCommand($command);
            }
            $handle && $this->container->invoke($handle);
        });
        return $this;
    }

    /**
     * 运行
     * @throws Throwable
     */
    public function run(): void
    {
        $this->discover(fn(ConsoleInterface $console) => $console->run());
    }

    /**
     * @return ContainerInterface
     */
    public function getContainer(): ContainerInterface
    {
        return $this->container;
    }

    /**
     * 获取服务配置
     * @param string $name
     * @param bool $loadConfigPath
     * @return array
     */
    public function getServiceConfig(string $name, bool $loadConfigPath = false): array
    {
        $getConfig = function () use ($name, $loadConfigPath) {
            $files = [];
            if ($loadConfigPath && $this->configExt === 'php') {
                $files[] = $this->getConfigPath() . DIRECTORY_SEPARATOR . $name . '.' . $this->configExt;
            }
            $config = [];
            foreach ($files as $file) {
                if (!is_file($file)) {
                    continue;
                }
                $config = array_merge($config, require $file);
            }
            return $config;
        };

        $config = $getConfig();

        return match ($name) {
            'providers', 'commands', 'listeners' => array_merge($config, isset($this->discoverConfig[$name]) ? array_column($this->discoverConfig[$name], 'class') : []),
            default => $config,
        };
    }

    /**
     * 获取引擎配置
     * @param string $name
     * @return array
     */
    public function getEngineConfig(string $name = 'engine'): array
    {
        $config = $this->getServiceConfig($name, true);
        $engineSettings = $config['settings'] ?? [];
        $servers = $this->getDiscoverConfig(ServiceDiscoverInterface::SERVICE_SERVER, []);
        foreach ($servers as $item) {
            ['class' => $class, 'args' => $args] = $item;
            $name = $args['name'] ?? null;
            $settings = array_merge([
                Constants::OPTION_WORKER_NUM => $args['num'] ?? get_cpu_num(),
                Constants::OPTION_ENABLED => $args['enabled'] ?? true,
                Constants::OPTION_ENABLE_COROUTINE => $args['enableCoroutine'] ?? null,
            ], $args['settings']);
            $cfgItem = $this->parseSetConfigVar([
                'name' => $name ?: class_basename($class),
                'type' => $args['type'],
                'host' => $args['host'] ?? '0.0.0.0',
                'port' => $args['port'] ?? 9501,
                'settings' => $settings,
            ], $engineSettings);
            $cfgItem['callbacks'] = $this->bindWorkerCallback($class);
            $config['workers'][] = $cfgItem;
        }

        $processList = $this->getDiscoverConfig(ServiceDiscoverInterface::SERVICE_PROCESS, []);
        $processConfig = $this->getServiceConfig(ServiceDiscoverInterface::SERVICE_PROCESS, true);
        foreach ($processConfig as $key => $item) {
            if (is_string($item)) {
                [$class, $args] = [$item, []];
            } else if (is_array($item)) {
                [$class, $args] = [$key, $item];
            }

            if (isset($class) && isset($args)) {
                $processList[] = ['class' => $class, 'args' => $args];
            }
        }

        foreach ($processList as $item) {
            ['class' => $class, 'args' => $args] = $item;
            $name = $args['name'] ?? null;
            $cfgItem = $this->parseSetConfigVar([
                'name' => $name ?: class_basename($class),
                'type' => WorkerType::WORKER_PROCESS,
                'settings' => [
                    Constants::OPTION_WORKER_NUM => $args['num'] ?? 1,
                    Constants::OPTION_ENABLED => $args['enabled'] ?? true,
                    Constants::OPTION_PROCESS_TICK_INTERVAL => $args['timespan'] ?? null,
                    Constants::OPTION_ENABLE_COROUTINE => $args['enableCoroutine'] ?? null,
                ],
            ], $engineSettings);
            $cfgItem['callbacks'] = $this->bindWorkerCallback($class);
            $config['workers'][] = $cfgItem;
        }

        return $config;
    }

    /**
     * @param mixed $class
     * @return array
     */
    protected function bindWorkerCallback(mixed $class): array
    {
        return EventBuilder::fromClass($class)->build();
    }

    /**
     * @param array $config
     * @param array $defaultConfig
     * @return array
     */
    protected function parseSetConfigVar(array $config, array $defaultConfig = []): array
    {
        foreach ($config as $key => $value) {
            if (is_string($value) && str_starts_with($value, '{')) {
                $config[$key] = Str::template($value, function ($var) use ($defaultConfig) {
                    return Arr::get($defaultConfig, $var, fn() => $this->dotEnv->get($var));
                });
            } else if (is_array($value)) {
                $config[$key] = $this->parseSetConfigVar($value, $defaultConfig[$key] ?? []);
            }
        }

        return $config;
    }

    /**
     * @param string|null $name
     * @param mixed|null $default
     * @return array
     */
    public function getDiscoverConfig(?string $name = null, mixed $default = null): array
    {
        return $name ? $this->discoverConfig[$name] ?? $default : $this->discoverConfig;
    }

    /**
     * Get the value of rootPath
     *
     * @return string
     */
    public function getRootPath(): string
    {
        return $this->rootPath;
    }

    /**
     * Set the value of rootPath
     *
     * @param string $rootPath
     * @return ApplicationInterface
     */
    public function setRootPath(string $rootPath): ApplicationInterface
    {
        $this->rootPath = rtrim($rootPath, DIRECTORY_SEPARATOR);
        return $this;
    }

    /**
     * Get the value of configPath
     *
     * @return string
     */
    public function getConfigPath(): string
    {
        return $this->configPath;
    }

    /**
     * Set the value of configPath
     *
     * @param string $configPath
     * @return ApplicationInterface
     */
    public function setConfigPath(string $configPath): ApplicationInterface
    {
        $this->configPath = rtrim($configPath, DIRECTORY_SEPARATOR);
        return $this;
    }

    /**
     * Get the value of runtimePath
     *
     * @return string
     */
    public function getRuntimePath(): string
    {
        return $this->runtimePath;
    }

    /**
     * Set the value of runtimePath
     *
     * @param string $runtimePath
     * @return ApplicationInterface
     */
    public function setRuntimePath(string $runtimePath): ApplicationInterface
    {
        $this->runtimePath = rtrim($runtimePath, DIRECTORY_SEPARATOR);
        return $this;
    }

    /**
     * @return string
     */
    public function getConfigExt(): string
    {
        return $this->configExt;
    }

    /**
     * @param string $configExt
     * @return self
     */
    public function setConfigExt(string $configExt): self
    {
        $this->configExt = $configExt;
        return $this;
    }

    /**
     * @return string
     */
    public function getEnvFile(): string
    {
        return $this->envFile;
    }

    /**
     * @param string $envFile
     * @return ApplicationInterface
     */
    public function setEnvFile(string $envFile): ApplicationInterface
    {
        $this->envFile = $envFile;
        return $this;
    }

    /**
     * @return bool
     */
    public function isInitialize(): bool
    {
        return $this->isInitialize;
    }

    /**
     * @param bool $isInitialize
     * @return ApplicationInterface
     */
    public function setIsInitialize(bool $isInitialize): ApplicationInterface
    {
        $this->isInitialize = $isInitialize;
        return $this;
    }
}
