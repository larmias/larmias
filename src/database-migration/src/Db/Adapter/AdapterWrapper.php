<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Db\Adapter;

use Larmias\Database\Migration\Db\Table\Column;
use Larmias\Database\Migration\Db\Table\Table;
use Larmias\Database\Migration\Migration\MigrationInterface;
use Larmias\Database\Migration\Util\Literal;
use PDO;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Adapter Wrapper.
 *
 * Proxy commands through to another adapter, allowing modification of
 * parameters during calls.
 */
abstract class AdapterWrapper implements AdapterInterface, WrapperInterface
{
    protected AdapterInterface $adapter;

    public function __construct(AdapterInterface $adapter)
    {
        $this->setAdapter($adapter);
    }

    public function setAdapter(AdapterInterface $adapter): AdapterInterface
    {
        $this->adapter = $adapter;

        return $this;
    }

    public function getAdapter(): AdapterInterface
    {
        return $this->adapter;
    }

    public function setOptions(array $options): AdapterInterface
    {
        $this->adapter->setOptions($options);

        return $this;
    }

    public function getOptions(): array
    {
        return $this->adapter->getOptions();
    }

    public function hasOption(string $name): bool
    {
        return $this->adapter->hasOption($name);
    }

    public function getOption(string $name): mixed
    {
        return $this->adapter->getOption($name);
    }

    public function setInput(InputInterface $input): AdapterInterface
    {
        $this->adapter->setInput($input);

        return $this;
    }

    public function getInput(): InputInterface
    {
        return $this->adapter->getInput();
    }

    public function setOutput(OutputInterface $output): AdapterInterface
    {
        $this->adapter->setOutput($output);

        return $this;
    }

    public function getOutput(): OutputInterface
    {
        return $this->adapter->getOutput();
    }

    public function getColumnForType(string $columnName, string $type, array $options): Column
    {
        return $this->adapter->getColumnForType($columnName, $type, $options);
    }

    public function connect(): void
    {
        $this->getAdapter()->connect();
    }

    public function disconnect(): void
    {
        $this->getAdapter()->disconnect();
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
     * @param array<string, mixed> $row
     */
    public function insert(Table $table, array $row): void
    {
        $this->getAdapter()->insert($table, $row);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    public function bulkinsert(Table $table, array $rows): void
    {
        $this->getAdapter()->bulkinsert($table, $rows);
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

    public function getVersions(): array
    {
        return $this->getAdapter()->getVersions();
    }

    public function getVersionLog(): array
    {
        return $this->getAdapter()->getVersionLog();
    }

    public function migrated(MigrationInterface $migration, string $direction, string $startTime, string $endTime): AdapterInterface
    {
        $this->getAdapter()->migrated($migration, $direction, $startTime, $endTime);

        return $this;
    }

    public function toggleBreakpoint(MigrationInterface $migration): AdapterInterface
    {
        $this->getAdapter()->toggleBreakpoint($migration);

        return $this;
    }

    public function resetAllBreakpoints(): int
    {
        return $this->getAdapter()->resetAllBreakpoints();
    }

    public function setBreakpoint(MigrationInterface $migration): AdapterInterface
    {
        $this->getAdapter()->setBreakpoint($migration);

        return $this;
    }

    public function unsetBreakpoint(MigrationInterface $migration): AdapterInterface
    {
        $this->getAdapter()->unsetBreakpoint($migration);

        return $this;
    }

    public function createSchemaTable(): void
    {
        $this->getAdapter()->createSchemaTable();
    }

    public function getColumnTypes(): array
    {
        return $this->getAdapter()->getColumnTypes();
    }

    public function isValidColumnType(Column $column): bool
    {
        return $this->getAdapter()->isValidColumnType($column);
    }

    public function hasTransactions(): bool
    {
        return $this->getAdapter()->hasTransactions();
    }

    public function beginTransaction(): void
    {
        $this->getAdapter()->beginTransaction();
    }

    public function commitTransaction(): void
    {
        $this->getAdapter()->commitTransaction();
    }

    public function rollbackTransaction(): void
    {
        $this->getAdapter()->rollbackTransaction();
    }

    public function quoteTableName(string $tableName): string
    {
        return $this->getAdapter()->quoteTableName($tableName);
    }

    public function quoteColumnName(string $columnName): string
    {
        return $this->getAdapter()->quoteColumnName($columnName);
    }

    public function hasTable(string $tableName): bool
    {
        return $this->getAdapter()->hasTable($tableName);
    }

    public function createTable(Table $table, array $columns = [], array $indexes = []): void
    {
        $this->getAdapter()->createTable($table, $columns, $indexes);
    }

    public function getColumns(string $tableName): array
    {
        return $this->getAdapter()->getColumns($tableName);
    }

    public function hasColumn(string $tableName, string $columnName): bool
    {
        return $this->getAdapter()->hasColumn($tableName, $columnName);
    }

    public function hasIndex(string $tableName, array|string $columns): bool
    {
        return $this->getAdapter()->hasIndex($tableName, $columns);
    }

    public function hasIndexByName(string $tableName, string $indexName): bool
    {
        return $this->getAdapter()->hasIndexByName($tableName, $indexName);
    }

    public function hasPrimaryKey(string $tableName, $columns, ?string $constraint = null): bool
    {
        return $this->getAdapter()->hasPrimaryKey($tableName, $columns, $constraint);
    }

    public function hasForeignKey(string $tableName, $columns, ?string $constraint = null): bool
    {
        return $this->getAdapter()->hasForeignKey($tableName, $columns, $constraint);
    }

    /**
     * @return array<string, mixed>
     */
    public function getSqlType(Literal|string $type, ?int $limit = null): array
    {
        return $this->getAdapter()->getSqlType($type, $limit);
    }

    public function createDatabase(string $name, array $options = []): void
    {
        $this->getAdapter()->createDatabase($name, $options);
    }

    public function hasDatabase(string $name): bool
    {
        return $this->getAdapter()->hasDatabase($name);
    }

    public function dropDatabase(string $name): void
    {
        $this->getAdapter()->dropDatabase($name);
    }

    public function createSchema(string $schemaName = 'public'): void
    {
        $this->getAdapter()->createSchema($schemaName);
    }

    public function dropSchema(string $schemaName): void
    {
        $this->getAdapter()->dropSchema($schemaName);
    }

    public function truncateTable(string $tableName): void
    {
        $this->getAdapter()->truncateTable($tableName);
    }

    public function castToBool($value): mixed
    {
        return $this->getAdapter()->castToBool($value);
    }

    public function getConnection(): PDO
    {
        return $this->getAdapter()->getConnection();
    }

    /**
     * @param array<int, mixed> $updateSequences
     * @return array<string, mixed>
     */
    public function preExecuteActions(array $updateSequences): array
    {
        return $this->getAdapter()->preExecuteActions($updateSequences);
    }

    public function executeActions(Table $table, array $actions): void
    {
        $this->getAdapter()->executeActions($table, $actions);
    }

    /**
     * @param array<int, string> $tableNames
     * @param array<string, mixed> $preOptions
     */
    public function postExecuteActions(array $tableNames, array $preOptions): void
    {
        $this->getAdapter()->postExecuteActions($tableNames, $preOptions);
    }
}
