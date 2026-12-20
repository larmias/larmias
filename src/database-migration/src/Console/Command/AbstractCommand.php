<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Console\Command;

use InvalidArgumentException;
use Larmias\Collection\Arr;
use Larmias\Command\Command;
use Larmias\Command\Events\AfterExecute;
use Larmias\Command\Events\AfterHandle;
use Larmias\Command\Events\BeforeHandle;
use Larmias\Command\Events\FailToHandle;
use Larmias\Command\Exceptions\Handler\ExceptionHandler;
use Larmias\Contracts\ApplicationInterface;
use Larmias\Contracts\ConfigInterface as ContainerConfigInterface;
use Larmias\Database\Migration\Config\Config;
use Larmias\Database\Migration\Config\ConfigInterface;
use Larmias\Database\Migration\Db\Adapter\AdapterInterface;
use Larmias\Database\Migration\Db\Adapter\SQLiteAdapter;
use Larmias\Database\Migration\Migration\Manager;
use Larmias\Database\Migration\Util\Util;
use Larmias\ExceptionHandler\Contracts\ExceptionHandlerDispatcherInterface;
use Larmias\Framework\Support\ApplicationInitializer;
use RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

use function array_merge;
use function is_dir;
use function is_string;
use function is_writable;
use function mkdir;
use function sprintf;

/**
 * Base command for database migration commands.
 */
abstract class AbstractCommand extends Command
{
    public const FORMAT_JSON = 'json';

    public const FORMAT_DEFAULT = 'php';

    public const CODE_SUCCESS = 0;

    public const CODE_ERROR = 1;

    public const CODE_STATUS_MISSING = 2;

    public const CODE_STATUS_DOWN = 3;

    /**
     * The location of the default change migration template.
     */
    protected const DEFAULT_CHANGE_MIGRATION_TEMPLATE = '/../../Migration/Migration.change.template.php.dist';

    /**
     * The location of the default up/down migration template.
     */
    protected const DEFAULT_UP_DOWN_MIGRATION_TEMPLATE = '/../../Migration/Migration.up_down.template.php.dist';

    /**
     * The location of the default seed template.
     */
    protected const DEFAULT_SEED_TEMPLATE = '/../../Seed/Seed.template.php.dist';

    protected ?ConfigInterface $migrationConfig = null;

    protected ?AdapterInterface $adapter = null;

    protected ?Manager $manager = null;

    protected int $verbosityLevel = OutputInterface::OUTPUT_NORMAL | OutputInterface::VERBOSITY_NORMAL;

    protected int $exitCode = self::CODE_SUCCESS;

    /**
     * @return array<int, array<int, mixed>>
     */
    public function getOptions(): array
    {
        return [
            ['connection', 'c', InputOption::VALUE_REQUIRED, 'The database connection name'],
        ];
    }

    /**
     * Set migration config explicitly.
     *
     * @return $this
     */
    public function setMigrationConfig(ConfigInterface $config): self
    {
        $this->migrationConfig = $config;

        return $this;
    }

    /**
     * Get the migration config (built from the container by default).
     */
    protected function config(): ConfigInterface
    {
        if ($this->migrationConfig !== null) {
            return $this->migrationConfig;
        }

        if (! isset($this->container)) {
            throw new RuntimeException('Container is not set for migration command.');
        }

        return $this->migrationConfig = Config::fromContainer($this->container);
    }

    /**
     * Get the connection name (option -> migration config -> database default).
     */
    protected function connectionName(): string
    {
        $option = $this->input->getOption('connection');
        if (is_string($option) && $option !== '') {
            return $option;
        }

        return $this->config()->getDefaultEnvironment();
    }

    /**
     * Get the migration manager.
     */
    protected function manager(): Manager
    {
        if ($this->manager !== null) {
            $this->manager->setInput($this->input);
            $this->manager->setOutput($this->output);

            return $this->manager;
        }

        $manager = new Manager($this->config(), $this->input, $this->output);
        $manager->setVerbosityLevel($this->verbosityLevel);
        if (isset($this->container)) {
            $manager->setContainer($this->container);
        }

        return $this->manager = $manager;
    }

    /**
     * Write out environment information.
     */
    protected function writeEnvironmentOutput(?string &$environment, ?OutputInterface $output = null): bool
    {
        $output ??= $this->output;

        if ($environment === null) {
            $environment = $this->config()->getDefaultEnvironment();
            $output->writeln('<comment>warning</comment> no connection specified, defaulting to: ' . $environment, $this->verbosityLevel);
        } else {
            $output->writeln('<info>using connection</info> ' . $environment, $this->verbosityLevel);
        }

        if (! $this->config()->hasEnvironment($environment)) {
            $this->getErrorOutput($output)->writeln(sprintf('<error>The connection "%s" does not exist</error>', $environment));

            return false;
        }

        return true;
    }

    /**
     * Write out connection information.
     */
    protected function writeInformationOutput(?string &$environment): bool
    {
        if (! $this->writeEnvironmentOutput($environment)) {
            return false;
        }

        $envOptions = $this->config()->getEnvironment($environment);
        if (isset($envOptions['adapter'])) {
            $this->output->writeln('<info>using adapter</info> ' . $envOptions['adapter'], $this->verbosityLevel);
        }

        if (isset($envOptions['wrapper'])) {
            $this->output->writeln('<info>using wrapper</info> ' . $envOptions['wrapper'], $this->verbosityLevel);
        }

        if (isset($envOptions['name'])) {
            $name = $envOptions['name'];
            $adapter = $envOptions['adapter'] ?? null;
            if ($adapter === 'sqlite' && empty($envOptions['dsn'])) {
                $name .= SQLiteAdapter::getSuffix($envOptions);
            }
            $this->output->writeln('<info>using database</info> ' . $name, $this->verbosityLevel);
        } else {
            $this->getErrorOutput($this->output)->writeln('<error>Could not determine database name! Please specify a database name in your config file.</error>');

            return false;
        }

        if (isset($envOptions['table_prefix'])) {
            $this->output->writeln('<info>using table prefix</info> ' . $envOptions['table_prefix'], $this->verbosityLevel);
        }
        if (isset($envOptions['table_suffix'])) {
            $this->output->writeln('<info>using table suffix</info> ' . $envOptions['table_suffix'], $this->verbosityLevel);
        }

        if ($this->output->getVerbosity() >= OutputInterface::VERBOSITY_VERBOSE) {
            $this->output->writeln('<info>using migration table</info> ' . ($envOptions['migration_table'] ?? ''), $this->verbosityLevel);
            $this->output->writeln('<info>using version order</info> ' . $this->config()->getVersionOrder(), $this->verbosityLevel);
        }

        return true;
    }

    /**
     * Returns the error output to use.
     */
    protected static function getErrorOutput(OutputInterface $output): OutputInterface
    {
        if ($output instanceof SymfonyStyle) {
            return $output->getErrorStyle();
        }

        return $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
    }

    /**
     * Verify that the migration directory exists and is writable.
     */
    protected function verifyMigrationDirectory(string $path): void
    {
        if (! is_dir($path)) {
            throw new InvalidArgumentException(sprintf('Migration directory "%s" does not exist', $path));
        }

        if (! is_writable($path)) {
            throw new InvalidArgumentException(sprintf('Migration directory "%s" is not writable', $path));
        }
    }

    /**
     * Verify that the seed directory exists and is writable.
     */
    protected function verifySeedDirectory(string $path): void
    {
        if (! is_dir($path)) {
            throw new InvalidArgumentException(sprintf('Seed directory "%s" does not exist', $path));
        }

        if (! is_writable($path)) {
            throw new InvalidArgumentException(sprintf('Seed directory "%s" is not writable', $path));
        }
    }

    /**
     * Returns the migration template filename for the given style.
     */
    protected function getMigrationTemplateFilename(string $style): string
    {
        $template = $style === Config::TEMPLATE_STYLE_CHANGE
            ? self::DEFAULT_CHANGE_MIGRATION_TEMPLATE
            : self::DEFAULT_UP_DOWN_MIGRATION_TEMPLATE;

        return __DIR__ . $template;
    }

    /**
     * Returns the seed template filename.
     */
    protected function getSeedTemplateFilename(): string
    {
        return __DIR__ . self::DEFAULT_SEED_TEMPLATE;
    }

    /**
     * Report path list like upstream Phinx bootstrap does.
     *
     * @return string[]
     */
    protected function resolveGlobbedPaths(mixed $paths): array
    {
        return Util::globAll((array) $paths);
    }

    /**
     * Ensure a directory exists.
     *
     * @return bool True when the directory was created, false when it already existed
     */
    protected function ensureDirectory(string $path): bool
    {
        if (is_dir($path)) {
            return false;
        }

        if (! mkdir($path, 0755, true) && ! is_dir($path)) {
            throw new RuntimeException(sprintf('The directory "%s" could not be created', $path));
        }

        return true;
    }

    /**
     * 非引擎命令执行前确保应用已完成初始化，保证配置与 Provider 可用。
     */
    protected function ensureApplicationInitialized(): void
    {
        if (! isset($this->container)) {
            return;
        }

        if (! $this->container->has(ApplicationInterface::class) && ! $this->container->exists(ApplicationInterface::class)) {
            return;
        }

        $app = $this->container->get(ApplicationInterface::class);
        if ($app instanceof ApplicationInterface) {
            ApplicationInitializer::ensure($app);
        }
    }

    /**
     * Execute the command with larmias events and exit code control.
     *
     * @throws Throwable
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->exitCode = self::CODE_SUCCESS;

        try {
            if (! isset($this->container)) {
                throw new RuntimeException('Container is not set.');
            }

            $this->ensureApplicationInitialized();

            $this->eventDispatcher?->dispatch(new BeforeHandle($this));
            $this->container->invoke([$this, 'handle']);
            $this->eventDispatcher?->dispatch(new AfterHandle($this));
        } catch (Throwable $e) {
            $this->eventDispatcher?->dispatch(new FailToHandle($this, $e));

            $code = self::CODE_ERROR;
            try {
                $handlers = [];
                $config = $this->container->has(ContainerConfigInterface::class)
                    ? $this->container->get(ContainerConfigInterface::class)
                    : null;
                if ($config instanceof ContainerConfigInterface) {
                    $handlers = array_merge($handlers, Arr::wrap($config->get('exceptions.handler.command', [])));
                }
                $handlers[] = ExceptionHandler::class;
                /** @var ExceptionHandlerDispatcherInterface $dispatcher */
                $dispatcher = $this->container->get(ExceptionHandlerDispatcherInterface::class);
                $result = $dispatcher->dispatch($e, $handlers, $this);
                if (is_int($result) && $result !== 0) {
                    $code = $result;
                }
            } catch (Throwable) {
                $this->output->writeln('<error>' . $e->getMessage() . '</error>');
            }

            $this->exitCode = $code;
        } finally {
            $this->eventDispatcher?->dispatch(new AfterExecute($this));
        }

        return $this->exitCode;
    }
}
