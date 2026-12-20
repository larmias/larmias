<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Config;

use Closure;
use InvalidArgumentException;
use Larmias\Contracts\ApplicationInterface;
use Larmias\Contracts\ConfigInterface as ContainerConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Database\Connections\MysqlConnection;
use Larmias\Database\Connections\PgsqlConnection;
use Larmias\Database\Connections\SqliteConnection;
use Larmias\Database\Migration\Db\Adapter\SQLiteAdapter;
use Larmias\Database\Migration\Util\Util;
use RuntimeException;
use UnexpectedValueException;

use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_merge;
use function count;
use function dirname;
use function getenv;
use function in_array;
use function is_array;
use function is_scalar;
use function is_string;
use function ltrim;
use function preg_match;
use function realpath;
use function rtrim;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strrchr;
use function strtolower;
use function substr;
use function trigger_error;
use function trim;

use const E_USER_DEPRECATED;

/**
 * Migration configuration bridge for larmias.
 *
 * Turns larmias `migration` + `database` config arrays into the values array
 * expected by the migration internals (Manager / Environment / Adapter).
 */
class Config implements ConfigInterface, NamespaceAwareInterface
{
    use NamespaceAwareTrait;

    /**
     * The value that identifies a version order by creation time.
     */
    public const VERSION_ORDER_CREATION_TIME = 'creation';

    /**
     * The value that identifies a version order by execution time.
     */
    public const VERSION_ORDER_EXECUTION_TIME = 'execution';

    public const TEMPLATE_STYLE_CHANGE = 'change';

    public const TEMPLATE_STYLE_UP_DOWN = 'up_down';

    public const DEFAULT_VERSION_TABLE = 'migrations';

    public const DEFAULT_BASE_CLASS = 'Larmias\Database\Migration\Migration\AbstractMigration';

    public const DEFAULT_SEED_CLASS = 'Larmias\Database\Migration\Seed\AbstractSeed';

    public const DEFAULT_NAMESPACE = 'Database\Migrations';

    /**
     * Supported connection types.
     *
     * @var string[]
     */
    protected const SUPPORTED_TYPES = ['mysql', 'pgsql', 'sqlite'];

    /**
     * Connection type aliases mapped to their canonical adapter name.
     *
     * @var array<string, string>
     */
    protected const TYPE_ALIASES = [
        'postgres' => 'pgsql',
        'postgresql' => 'pgsql',
    ];

    /**
     * @var array<string, mixed>
     */
    protected array $values = [];

    protected ?string $configFilePath = null;

    protected ?ContainerInterface $container = null;

    /**
     * @param array<string, mixed> $migration Migration config, e.g. config('migration', [])
     * @param array<string, mixed> $database Database config, e.g. config('database', [])
     * @param null|string $basePath Application root path used to resolve relative paths
     */
    public function __construct(array $migration = [], array $database = [], ?string $basePath = null)
    {
        $this->values = $this->buildValues($migration, $database, $basePath);

        $flags = $this->values['feature_flags'] ?? [];
        FeatureFlags::setFlagsFromConfig(is_array($flags) ? $flags : []);
    }

    /**
     * Build a Config instance from the container (used by console commands).
     */
    public static function fromContainer(ContainerInterface $container): self
    {
        /** @var ContainerConfigInterface $config */
        $config = $container->get(ContainerConfigInterface::class);

        $migration = $config->get('migration', []);
        $database = $config->get('database', []);

        $basePath = null;
        if ($container->has(ApplicationInterface::class)) {
            $app = $container->get(ApplicationInterface::class);
            if ($app instanceof ApplicationInterface) {
                $basePath = $app->getRootPath();
            }
        }

        $instance = new self(
            is_array($migration) ? $migration : [],
            is_array($database) ? $database : [],
            $basePath,
        );
        $instance->setContainer($container);

        return $instance;
    }

    /**
     * Sets the container.
     *
     * @return $this
     */
    public function setContainer(ContainerInterface $container): self
    {
        $this->container = $container;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getEnvironments(): ?array
    {
        if (isset($this->values['environments'])) {
            $environments = [];
            foreach ($this->values['environments'] as $key => $value) {
                if (is_array($value)) {
                    $environments[$key] = $value;
                }
            }

            return $environments;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function getEnvironment(string $name): ?array
    {
        $environments = $this->getEnvironments();

        if (isset($environments[$name])) {
            if (
                isset($this->values['environments']['default_migration_table'])
                && ! isset($environments[$name]['migration_table'])
            ) {
                $environments[$name]['migration_table']
                    = $this->values['environments']['default_migration_table'];
            }

            if (
                isset($environments[$name]['adapter'])
                && $environments[$name]['adapter'] === 'sqlite'
                && SQLiteAdapter::isMemory($environments[$name])
            ) {
                $environments[$name]['name'] = SQLiteAdapter::MEMORY;
            }

            return $this->parseAgnosticDsn($environments[$name]);
        }

        return null;
    }

    public function hasEnvironment(string $name): bool
    {
        return $this->getEnvironment($name) !== null;
    }

    public function getDefaultEnvironment(): string
    {
        // The $MIGRATION_ENVIRONMENT variable overrides all other default settings
        $env = getenv('MIGRATION_ENVIRONMENT');
        if (empty($env)) {
            // Legacy fallback for environments migrated from upstream Phinx
            $env = getenv('PHINX_ENVIRONMENT');
        }
        if (! empty($env)) {
            if ($this->hasEnvironment($env)) {
                return $env;
            }

            throw new RuntimeException(sprintf(
                'The environment configuration (read from $MIGRATION_ENVIRONMENT) for \'%s\' is missing',
                $env,
            ));
        }

        // deprecated: to be removed 0.13
        if (isset($this->values['environments']['default_database'])) {
            trigger_error('default_database in the config has been deprecated since 0.12, use default_environment instead.', E_USER_DEPRECATED);
            $this->values['environments']['default_environment'] = $this->values['environments']['default_database'];
        }

        // if the user has configured a default environment then use it,
        // providing it actually exists!
        if (isset($this->values['environments']['default_environment'])) {
            if ($this->hasEnvironment($this->values['environments']['default_environment'])) {
                return $this->values['environments']['default_environment'];
            }

            throw new RuntimeException(sprintf(
                'The environment configuration for \'%s\' is missing',
                $this->values['environments']['default_environment'],
            ));
        }

        // else default to the first available one
        $environments = $this->getEnvironments();
        if (is_array($environments) && count($environments) > 0) {
            $names = array_keys($environments);

            return (string) $names[0];
        }

        throw new RuntimeException('Could not find a default environment');
    }

    public function getAlias($alias): ?string
    {
        return ! empty($this->values['aliases'][$alias]) ? $this->values['aliases'][$alias] : null;
    }

    public function getAliases(): array
    {
        return ! empty($this->values['aliases']) ? $this->values['aliases'] : [];
    }

    public function getConfigFilePath(): ?string
    {
        return $this->configFilePath;
    }

    /**
     * @throws UnexpectedValueException
     */
    public function getMigrationPaths(): array
    {
        if (! isset($this->values['paths']['migrations'])) {
            throw new UnexpectedValueException('Migrations path missing from config file');
        }

        if (is_string($this->values['paths']['migrations'])) {
            $this->values['paths']['migrations'] = [$this->values['paths']['migrations']];
        }

        return $this->values['paths']['migrations'];
    }

    /**
     * @throws UnexpectedValueException
     */
    public function getSeedPaths(): array
    {
        if (! isset($this->values['paths']['seeds'])) {
            throw new UnexpectedValueException('Seeds path missing from config file');
        }

        if (is_string($this->values['paths']['seeds'])) {
            $this->values['paths']['seeds'] = [$this->values['paths']['seeds']];
        }

        return $this->values['paths']['seeds'];
    }

    public function getMigrationBaseClassName(bool $dropNamespace = true): string
    {
        $className = ! isset($this->values['migration_base_class']) ? self::DEFAULT_BASE_CLASS : $this->values['migration_base_class'];

        return $dropNamespace ? (substr(strrchr($className, '\\'), 1) ?: $className) : $className;
    }

    public function getSeedBaseClassName(bool $dropNamespace = true): string
    {
        $className = ! isset($this->values['seed_base_class']) ? self::DEFAULT_SEED_CLASS : $this->values['seed_base_class'];

        return $dropNamespace ? (substr(strrchr($className, '\\'), 1) ?: $className) : $className;
    }

    public function getTemplateFile(): false|string
    {
        if (! isset($this->values['templates']['file'])) {
            return false;
        }

        return $this->values['templates']['file'];
    }

    public function getTemplateClass(): false|string
    {
        if (! isset($this->values['templates']['class'])) {
            return false;
        }

        return $this->values['templates']['class'];
    }

    public function getTemplateStyle(): string
    {
        if (! isset($this->values['templates']['style'])) {
            return self::TEMPLATE_STYLE_UP_DOWN;
        }

        return $this->values['templates']['style'] === self::TEMPLATE_STYLE_CHANGE ? self::TEMPLATE_STYLE_CHANGE : self::TEMPLATE_STYLE_UP_DOWN;
    }

    /**
     * @return array<string, mixed>
     */
    public function getDataDomain(): array
    {
        if (! isset($this->values['data_domain'])) {
            return [];
        }

        return $this->values['data_domain'];
    }

    public function getContainer(): ?ContainerInterface
    {
        if ($this->container !== null) {
            return $this->container;
        }

        if (! isset($this->values['container']) || ! $this->values['container'] instanceof ContainerInterface) {
            return null;
        }

        return $this->values['container'];
    }

    public function getVersionOrder(): string
    {
        if (! isset($this->values['version_order'])) {
            return self::VERSION_ORDER_CREATION_TIME;
        }

        return (string) $this->values['version_order'];
    }

    public function isVersionOrderCreationTime(): bool
    {
        $versionOrder = $this->getVersionOrder();

        return $versionOrder === self::VERSION_ORDER_CREATION_TIME;
    }

    public function getBootstrapFile(): false|string
    {
        if (! isset($this->values['paths']['bootstrap'])) {
            return false;
        }

        return $this->values['paths']['bootstrap'];
    }

    /**
     * @param mixed $id ID
     * @param mixed $value Value
     */
    public function offsetSet(mixed $id, mixed $value): void
    {
        $this->values[$id] = $value;
    }

    /**
     * @param mixed $id ID
     * @throws InvalidArgumentException
     */
    public function offsetGet(mixed $id): mixed
    {
        if (! array_key_exists($id, $this->values)) {
            throw new InvalidArgumentException(sprintf('Identifier "%s" is not defined.', $id));
        }

        return $this->values[$id] instanceof Closure ? $this->values[$id]($this) : $this->values[$id];
    }

    /**
     * @param mixed $id ID
     */
    public function offsetExists(mixed $id): bool
    {
        return isset($this->values[$id]);
    }

    /**
     * @param mixed $id ID
     */
    public function offsetUnset(mixed $id): void
    {
        unset($this->values[$id]);
    }

    public function getSeedTemplateFile(): ?string
    {
        return $this->values['templates']['seedFile'] ?? null;
    }

    /**
     * Build the Phinx-compatible values array.
     *
     * @param array<string, mixed> $migration
     * @param array<string, mixed> $database
     * @return array<string, mixed>
     */
    protected function buildValues(array $migration, array $database, ?string $basePath): array
    {
        $versionTable = $this->resolveVersionTable($migration);
        $namespace = $this->resolveNamespace($migration);
        $migrationPaths = $this->resolvePaths($migration['migration_paths'] ?? ['database/migrations'], $namespace, $basePath);
        $seedPaths = $this->resolvePaths($migration['seed_paths'] ?? ['database/seeds'], $namespace, $basePath);

        $connections = $database['connections'] ?? [];
        if (! is_array($connections)) {
            $connections = [];
        }

        $environments = [];
        foreach ($connections as $name => $connection) {
            if (! is_array($connection)) {
                continue;
            }
            $name = (string) $name;
            $environments[$name] = $this->buildEnvironment($connection, $migration, $versionTable, $basePath);
        }

        $defaultConnection = $this->resolveDefaultConnection($migration, $database, $environments);

        $order = (string) ($migration['version_order'] ?? self::VERSION_ORDER_CREATION_TIME);
        if (! in_array($order, [self::VERSION_ORDER_CREATION_TIME, self::VERSION_ORDER_EXECUTION_TIME], true)) {
            $order = self::VERSION_ORDER_CREATION_TIME;
        }

        $template = (string) ($migration['template'] ?? self::TEMPLATE_STYLE_UP_DOWN);
        if (! in_array($template, [self::TEMPLATE_STYLE_CHANGE, self::TEMPLATE_STYLE_UP_DOWN], true)) {
            $template = self::TEMPLATE_STYLE_UP_DOWN;
        }

        $values = [
            'paths' => [
                'migrations' => $migrationPaths,
                'seeds' => $seedPaths,
            ],
            'environments' => array_merge($environments, [
                'default_environment' => $defaultConnection,
                'default_migration_table' => $versionTable,
            ]),
            'version_order' => $order,
            'templates' => [
                'style' => $template,
            ],
            'migration_base_class' => (string) ($migration['migration_base_class'] ?? self::DEFAULT_BASE_CLASS),
            'seed_base_class' => (string) ($migration['seed_base_class'] ?? self::DEFAULT_SEED_CLASS),
        ];

        if (isset($migration['data_domain']) && is_array($migration['data_domain'])) {
            $values['data_domain'] = $migration['data_domain'];
        }
        if (isset($migration['aliases']) && is_array($migration['aliases'])) {
            $values['aliases'] = $migration['aliases'];
        }
        if (isset($migration['feature_flags']) && is_array($migration['feature_flags'])) {
            $values['feature_flags'] = $migration['feature_flags'];
        }
        if (isset($migration['template_file']) && is_string($migration['template_file'])) {
            $values['templates']['file'] = $migration['template_file'];
        }
        if (isset($migration['template_class']) && is_string($migration['template_class'])) {
            $values['templates']['class'] = $migration['template_class'];
        }
        if (isset($migration['seed_template_file']) && is_string($migration['seed_template_file'])) {
            $values['templates']['seedFile'] = $migration['seed_template_file'];
        }

        return $values;
    }

    /**
     * Build one environment entry from a larmias database connection config.
     *
     * @param array<string, mixed> $connection
     * @param array<string, mixed> $migration
     * @return array<string, mixed>
     */
    protected function buildEnvironment(array $connection, array $migration, string $versionTable, ?string $basePath = null): array
    {
        $rawType = strtolower(trim((string) ($connection['type'] ?? '')));
        $type = self::TYPE_ALIASES[$rawType] ?? $rawType;
        if (! in_array($type, self::SUPPORTED_TYPES, true)) {
            throw new InvalidArgumentException(sprintf(
                '暂不支持 %s，可用类型：mysql、pgsql、sqlite',
                $type === '' ? '(未配置)' : $type,
            ));
        }

        $prefix = $this->resolveTablePrefix($migration, $connection);
        $migrationTable = $prefix !== '' ? $prefix . $versionTable : $versionTable;

        $database = (string) ($connection['database'] ?? '');
        if ($type === 'sqlite') {
            $database = $this->resolveSqliteDatabase($database, $basePath);
            $connection['database'] = $database;
        }

        $environment = [
            'adapter' => $type,
            'name' => $database,
            'migration_table' => $migrationTable,
        ];

        if (array_key_exists('host', $connection) && $connection['host'] !== null && $connection['host'] !== '') {
            $environment['host'] = $connection['host'];
        }
        if (array_key_exists('port', $connection) && $connection['port'] !== null && $connection['port'] !== '') {
            $environment['port'] = (int) $connection['port'];
        }
        if (array_key_exists('username', $connection)) {
            $environment['user'] = $connection['username'];
        }
        if (array_key_exists('password', $connection)) {
            $environment['pass'] = $connection['password'];
        }
        if (! empty($connection['charset'])) {
            $environment['charset'] = $connection['charset'];
        }
        if (! empty($connection['collation'])) {
            $environment['collation'] = $connection['collation'];
        }
        if (! empty($connection['socket'])) {
            $environment['unix_socket'] = $connection['socket'];
        }
        if (! empty($connection['options']) && is_array($connection['options'])) {
            $environment['options'] = $connection['options'];
        }
        if ($type === 'pgsql') {
            $schema = $connection['schema'] ?? 'public';
            $environment['schema'] = is_string($schema) && $schema !== '' ? $schema : 'public';
        }
        if ($prefix !== '') {
            $environment['table_prefix'] = $prefix;
        }

        $environment['dsn'] = $this->resolveDsn($type, $connection);

        return $environment;
    }

    /**
     * Resolve a SQLite database path against the application base path.
     */
    protected function resolveSqliteDatabase(string $database, ?string $basePath): string
    {
        $database = trim($database);
        if ($database === '' || $database === ':memory:' || str_starts_with($database, 'file:')) {
            return $database;
        }

        return $this->absolutePath($database, $basePath);
    }

    /**
     * Resolve table prefix according to the plan:
     * migration.table_prefix ?? database.connections[x].prefix ?? ''; explicit '' disables it.
     *
     * @param array<string, mixed> $migration
     * @param array<string, mixed> $connection
     */
    protected function resolveTablePrefix(array $migration, array $connection): string
    {
        if (array_key_exists('table_prefix', $migration) && $migration['table_prefix'] !== null) {
            return (string) $migration['table_prefix'];
        }

        return (string) ($connection['prefix'] ?? '');
    }

    /**
     * Resolve the PDO DSN using the larmias connection implementation.
     *
     * @param array<string, mixed> $connection
     */
    protected function resolveDsn(string $type, array $connection): string
    {
        $class = match ($type) {
            'mysql' => MysqlConnection::class,
            'pgsql' => PgsqlConnection::class,
            default => SqliteConnection::class,
        };

        /** @var MysqlConnection|PgsqlConnection|SqliteConnection $instance */
        $instance = new $class($connection);

        return $instance->parseDsn($connection);
    }

    /**
     * @param array<string, mixed> $migration
     */
    protected function resolveVersionTable(array $migration): string
    {
        $versionTable = isset($migration['version_table']) ? trim((string) $migration['version_table']) : '';

        return $versionTable !== '' ? $versionTable : self::DEFAULT_VERSION_TABLE;
    }

    /**
     * @param array<string, mixed> $migration
     */
    protected function resolveNamespace(array $migration): string
    {
        if (! array_key_exists('namespace', $migration) || $migration['namespace'] === null) {
            return self::DEFAULT_NAMESPACE;
        }

        return trim((string) $migration['namespace'], '\\');
    }

    /**
     * Resolve configured paths to absolute paths keyed by namespace.
     *
     * @return array<int|string, string>
     */
    protected function resolvePaths(mixed $paths, string $namespace, ?string $basePath): array
    {
        if (is_string($paths)) {
            $paths = [$paths];
        }
        if (! is_array($paths)) {
            return [];
        }

        $resolved = [];
        foreach ($paths as $key => $path) {
            if (! is_string($path) || trim($path) === '') {
                continue;
            }
            $absolute = $this->absolutePath($path, $basePath);
            if (is_string($key) && trim($key) !== '') {
                $resolved[trim($key, '\\')] = $absolute;
            } elseif ($namespace !== '' && ! array_key_exists($namespace, $resolved)) {
                $resolved[$namespace] = $absolute;
            } else {
                $resolved[] = $absolute;
            }
        }

        return $resolved;
    }

    /**
     * Convert a path to an absolute, forward-slash normalized path.
     */
    protected function absolutePath(string $path, ?string $basePath): string
    {
        $normalized = str_replace('\\', '/', trim($path));
        $isAbsolute = str_starts_with($normalized, '/') || preg_match('/^[A-Za-z]:\//', $normalized) === 1;
        if (! $isAbsolute && $basePath !== null && $basePath !== '') {
            $normalized = rtrim(str_replace('\\', '/', $basePath), '/') . '/' . ltrim($normalized, '/');
        }

        $real = realpath($normalized);
        $normalized = str_replace('\\', '/', $real !== false ? $real : $normalized);

        return $normalized !== '/' ? rtrim($normalized, '/') : '/';
    }

    /**
     * Resolve the default connection name.
     *
     * @param array<string, mixed> $migration
     * @param array<string, mixed> $database
     * @param array<string, array<string, mixed>> $environments
     */
    protected function resolveDefaultConnection(array $migration, array $database, array $environments): string
    {
        $connection = $migration['connection'] ?? null;
        if (! is_string($connection) || trim($connection) === '') {
            $connection = $database['default'] ?? null;
        }
        if (! is_string($connection) || trim($connection) === '') {
            $connection = null;
        }

        if ($connection !== null) {
            $connection = trim($connection);
            if (! isset($environments[$connection])) {
                if (! isset($database['connections'][$connection])) {
                    throw new InvalidArgumentException(sprintf('数据库连接 "%s" 未配置', $connection));
                }
                throw new InvalidArgumentException(sprintf('数据库连接 "%s" 配置无效', $connection));
            }

            return $connection;
        }

        if ($environments !== []) {
            return (string) array_key_first($environments);
        }

        throw new InvalidArgumentException('没有可用的数据库连接，请检查 database 配置');
    }

    /**
     * Parse a database-agnostic DSN into individual options.
     *
     * @param array<string, mixed> $options Options
     * @return array<string, mixed>
     */
    protected function parseAgnosticDsn(array $options): array
    {
        $parsed = Util::parseDsn($options['dsn'] ?? '');
        if ($parsed) {
            unset($options['dsn']);
        }

        $options += $parsed;

        return $options;
    }

    /**
     * Replace tokens in the specified array.
     *
     * @param array<string, mixed> $arr Array to replace
     * @return array<string, mixed>
     */
    protected function replaceTokens(array $arr): array
    {
        // Get environment variables
        $tokens = [];
        foreach (array_merge($_ENV, $_SERVER) as $varname => $varvalue) {
            $name = (string) $varname;
            if ((str_starts_with($name, 'MIGRATION_') || str_starts_with($name, 'PHINX_'))
                && is_scalar($varvalue)
            ) {
                $tokens['%%' . $name . '%%'] = (string) $varvalue;
            }
        }

        // Defined tokens
        $configPath = (string) $this->getConfigFilePath();
        $configDir = $this->getConfigFilePath() !== null ? dirname($this->getConfigFilePath()) : '';
        $tokens['%%MIGRATION_CONFIG_PATH%%'] = $configPath;
        $tokens['%%MIGRATION_CONFIG_DIR%%'] = $configDir;
        // Legacy tokens for upstream compatibility
        $tokens['%%PHINX_CONFIG_PATH%%'] = $configPath;
        $tokens['%%PHINX_CONFIG_DIR%%'] = $configDir;

        return $this->recurseArrayForTokens($arr, $tokens);
    }

    /**
     * Recurse an array for the specified tokens and replace them.
     *
     * @param array<int|string, mixed> $arr Array to recurse
     * @param array<string, string> $tokens Array of tokens to search for
     * @return array<int|string, mixed>
     */
    protected function recurseArrayForTokens(array $arr, array $tokens): array
    {
        $out = [];
        foreach ($arr as $name => $value) {
            if (is_array($value)) {
                $out[$name] = $this->recurseArrayForTokens($value, $tokens);
                continue;
            }
            if (is_string($value)) {
                foreach ($tokens as $token => $tval) {
                    $value = str_replace($token, $tval, $value);
                }
                $out[$name] = $value;
                continue;
            }
            $out[$name] = $value;
        }

        return $out;
    }
}
