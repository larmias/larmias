<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Seed;

use Larmias\Database\Migration\Db\Adapter\AdapterInterface;
use Larmias\Database\Migration\Db\Table;
use RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Abstract Seed Class.
 *
 * It is expected that the seeds you write extend from this class.
 *
 * This abstract class proxies the various database methods to your specified
 * adapter.
 */
abstract class AbstractSeed implements SeedInterface
{
    protected string $environment;

    protected AdapterInterface $adapter;

    protected InputInterface $input;

    protected OutputInterface $output;

    /**
     * Override to specify dependencies for dependency injection from the configured PSR-11 container.
     */
    public function __construct()
    {
    }

    public function run(): void
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function getDependencies(): array
    {
        return [];
    }

    public function setEnvironment(string $environment)
    {
        $this->environment = $environment;

        return $this;
    }

    public function getEnvironment(): string
    {
        return $this->environment;
    }

    public function setAdapter(AdapterInterface $adapter): SeedInterface
    {
        $this->adapter = $adapter;

        return $this;
    }

    public function getAdapter(): AdapterInterface
    {
        if (! isset($this->adapter)) {
            throw new RuntimeException('Cannot access `adapter` it has not been set');
        }

        return $this->adapter;
    }

    public function setInput(InputInterface $input)
    {
        $this->input = $input;

        return $this;
    }

    public function getInput(): InputInterface
    {
        return $this->input;
    }

    public function setOutput(OutputInterface $output): SeedInterface
    {
        $this->output = $output;

        return $this;
    }

    public function getOutput(): OutputInterface
    {
        return $this->output;
    }

    public function getName(): string
    {
        return static::class;
    }

    /**
     * @param array<int|string, mixed> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        return $this->getAdapter()->execute($sql, $params);
    }

    /**
     * @param array<int|string, mixed> $params
     */
    public function query(string $sql, array $params = []): mixed
    {
        return $this->getAdapter()->query($sql, $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchRow(string $sql): array|false
    {
        return $this->getAdapter()->fetchRow($sql);
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchAll(string $sql): array
    {
        return $this->getAdapter()->fetchAll($sql);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function insert(string $table, array $data): void
    {
        // convert to table object
        $table = new Table($table, [], $this->getAdapter());
        $table->insert($data)->save();
    }

    public function hasTable(string $tableName): bool
    {
        return $this->getAdapter()->hasTable($tableName);
    }

    public function table(string $tableName, array $options = []): Table
    {
        return new Table($tableName, $options, $this->getAdapter());
    }

    /**
     * Checks to see if the seed should be executed.
     *
     * Returns true by default.
     *
     * You can use this to prevent a seed from executing.
     */
    public function shouldExecute(): bool
    {
        return true;
    }
}
