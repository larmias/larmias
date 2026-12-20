<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Db\Adapter;

use RuntimeException;

/**
 * Adapter factory and registry.
 *
 * Used for registering adapters and creating instances of adapters.
 */
class AdapterFactory
{
    protected static ?AdapterFactory $instance = null;

    /**
     * Class map of database adapters, indexed by PDO::ATTR_DRIVER_NAME.
     *
     * @var array<string, AdapterInterface|string>
     * @phpstan-var array<string, AdapterInterface|class-string<AdapterInterface>>
     */
    protected array $adapters = [
        'mysql' => 'Larmias\Database\Migration\Db\Adapter\MysqlAdapter',
        'pgsql' => 'Larmias\Database\Migration\Db\Adapter\PostgresAdapter',
        'sqlite' => 'Larmias\Database\Migration\Db\Adapter\SQLiteAdapter',
    ];

    /**
     * Class map of adapters wrappers, indexed by name.
     *
     * @var array<string, string|WrapperInterface>
     */
    protected array $wrappers = [
        'prefix' => 'Larmias\Database\Migration\Db\Adapter\TablePrefixAdapter',
        'proxy' => 'Larmias\Database\Migration\Db\Adapter\ProxyAdapter',
        'timed' => 'Larmias\Database\Migration\Db\Adapter\TimedOutputAdapter',
    ];

    /**
     * Get the factory singleton instance.
     */
    public static function instance(): self
    {
        if (! static::$instance) {
            static::$instance = new self();
        }

        return static::$instance;
    }

    /**
     * Register an adapter class with a given name.
     *
     * @param string $name Name
     * @param object|string $class Class
     * @return $this
     * @throws RuntimeException
     */
    public function registerAdapter(string $name, object|string $class)
    {
        if (! is_subclass_of($class, 'Larmias\Database\Migration\Db\Adapter\AdapterInterface')) {
            throw new RuntimeException(sprintf(
                'Adapter class "%s" must implement Larmias\Database\Migration\Db\Adapter\AdapterInterface',
                is_string($class) ? $class : get_class($class),
            ));
        }
        $this->adapters[$name] = $class;

        return $this;
    }

    /**
     * Get an adapter instance by name.
     *
     * @param string $name Name
     * @param array<string, mixed> $options Options
     */
    public function getAdapter(string $name, array $options): AdapterInterface
    {
        $class = $this->getClass($name);

        return new $class($options);
    }

    /**
     * Add or replace a wrapper with a fully qualified class name.
     *
     * @param string $name Name
     * @param object|string $class Class
     * @return $this
     * @throws RuntimeException
     */
    public function registerWrapper(string $name, object|string $class)
    {
        if (! is_subclass_of($class, 'Larmias\Database\Migration\Db\Adapter\WrapperInterface')) {
            throw new RuntimeException(sprintf(
                'Wrapper class "%s" must be implement Larmias\Database\Migration\Db\Adapter\WrapperInterface',
                is_string($class) ? $class : get_class($class),
            ));
        }
        $this->wrappers[$name] = $class;

        return $this;
    }

    /**
     * Get a wrapper instance by name.
     *
     * @param string $name Name
     * @param AdapterInterface $adapter Adapter
     */
    public function getWrapper(string $name, AdapterInterface $adapter): AdapterWrapper
    {
        $class = $this->getWrapperClass($name);

        return new $class($adapter);
    }

    /**
     * Get an adapter class by name.
     *
     * @param string $name Name
     * @phpstan-return object|class-string<AdapterInterface>
     * @throws RuntimeException
     */
    protected function getClass(string $name): object|string
    {
        if (empty($this->adapters[$name])) {
            throw new RuntimeException(sprintf(
                'Adapter "%s" has not been registered',
                $name,
            ));
        }

        return $this->adapters[$name];
    }

    /**
     * Get a wrapper class by name.
     *
     * @param string $name Name
     * @throws RuntimeException
     */
    protected function getWrapperClass(string $name): string|WrapperInterface
    {
        if (empty($this->wrappers[$name])) {
            throw new RuntimeException(sprintf(
                'Wrapper "%s" has not been registered',
                $name,
            ));
        }

        return $this->wrappers[$name];
    }
}
