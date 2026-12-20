<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Db\Adapter;

use Larmias\Database\Migration\Db\Action\Action;
use Larmias\Database\Migration\Db\Plan\AlterTable;
use Larmias\Database\Migration\Db\Table\Column;
use Larmias\Database\Migration\Db\Table\Index;
use Larmias\Database\Migration\Db\Table\Table;
use Larmias\Database\Migration\Migration\MigrationInterface;
use Larmias\Database\Migration\Util\Literal;
use PDO;
use RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Adapter Interface.
 *
 * @method PDO getConnection()
 */
interface AdapterInterface
{
    public const PHINX_TYPE_STRING = 'string';

    public const PHINX_TYPE_CHAR = 'char';

    public const PHINX_TYPE_TEXT = 'text';

    public const PHINX_TYPE_INTEGER = 'integer';

    public const PHINX_TYPE_TINY_INTEGER = 'tinyinteger';

    public const PHINX_TYPE_SMALL_INTEGER = 'smallinteger';

    public const PHINX_TYPE_BIG_INTEGER = 'biginteger';

    public const PHINX_TYPE_BIT = 'bit';

    public const PHINX_TYPE_FLOAT = 'float';

    public const PHINX_TYPE_DECIMAL = 'decimal';

    public const PHINX_TYPE_DOUBLE = 'double';

    public const PHINX_TYPE_DATETIME = 'datetime';

    public const PHINX_TYPE_TIMESTAMP = 'timestamp';

    public const PHINX_TYPE_TIME = 'time';

    public const PHINX_TYPE_DATE = 'date';

    public const PHINX_TYPE_BINARY = 'binary';

    public const PHINX_TYPE_VARBINARY = 'varbinary';

    public const PHINX_TYPE_BINARYUUID = 'binaryuuid';

    public const PHINX_TYPE_BLOB = 'blob';

    public const PHINX_TYPE_TINYBLOB = 'tinyblob'; // Specific to Mysql.

    public const PHINX_TYPE_MEDIUMBLOB = 'mediumblob'; // Specific to Mysql

    public const PHINX_TYPE_LONGBLOB = 'longblob'; // Specific to Mysql

    public const PHINX_TYPE_BOOLEAN = 'boolean';

    public const PHINX_TYPE_JSON = 'json';

    public const PHINX_TYPE_JSONB = 'jsonb';

    public const PHINX_TYPE_UUID = 'uuid';

    public const PHINX_TYPE_NATIVEUUID = 'nativeuuid';

    public const PHINX_TYPE_FILESTREAM = 'filestream';

    // Geospatial database types
    public const PHINX_TYPE_GEOMETRY = 'geometry';

    public const PHINX_TYPE_GEOGRAPHY = 'geography';

    public const PHINX_TYPE_POINT = 'point';

    public const PHINX_TYPE_LINESTRING = 'linestring';

    public const PHINX_TYPE_POLYGON = 'polygon';

    public const PHINX_TYPES_GEOSPATIAL = [
        self::PHINX_TYPE_GEOMETRY,
        self::PHINX_TYPE_POINT,
        self::PHINX_TYPE_LINESTRING,
        self::PHINX_TYPE_POLYGON,
    ];

    // MySQL-specific types
    public const PHINX_TYPE_MEDIUM_INTEGER = 'mediuminteger';

    public const PHINX_TYPE_SET = 'set';

    public const PHINX_TYPE_YEAR = 'year';

    // Supported by MySQL and PostgreSQL
    public const PHINX_TYPE_ENUM = 'enum';

    // only for postgresql so far
    public const PHINX_TYPE_CIDR = 'cidr';

    public const PHINX_TYPE_INET = 'inet';

    public const PHINX_TYPE_MACADDR = 'macaddr';

    public const PHINX_TYPE_INTERVAL = 'interval';

    /**
     * Get all migrated version numbers.
     *
     * @return array<int>
     */
    public function getVersions(): array;

    /**
     * Get all migration log entries, indexed by version creation time and sorted ascendingly by the configuration's
     * version order option.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getVersionLog(): array;

    /**
     * Set adapter configuration options.
     *
     * @param array<string, mixed> $options Options
     * @return $this
     */
    public function setOptions(array $options);

    /**
     * Get all adapter options.
     *
     * @return array<string, mixed>
     */
    public function getOptions(): array;

    /**
     * Check if an option has been set.
     *
     * @param string $name Name
     */
    public function hasOption(string $name): bool;

    /**
     * Get a single adapter option, or null if the option does not exist.
     *
     * @param string $name Name
     */
    public function getOption(string $name): mixed;

    /**
     * Sets the console input.
     *
     * @param InputInterface $input Input
     * @return $this
     */
    public function setInput(InputInterface $input);

    /**
     * Gets the console input.
     */
    public function getInput(): ?InputInterface;

    /**
     * Sets the console output.
     *
     * @param OutputInterface $output Output
     * @return $this
     */
    public function setOutput(OutputInterface $output);

    /**
     * Gets the console output.
     */
    public function getOutput(): OutputInterface;

    /**
     * Returns a new Larmias\Database\Migration\Db\Table\Column using the existent data domain.
     *
     * @param string $columnName The desired column name
     * @param string $type The type for the column. Can be a data domain type.
     * @param array<string, mixed> $options Options array
     */
    public function getColumnForType(string $columnName, string $type, array $options): Column;

    /**
     * Records a migration being run.
     *
     * @param MigrationInterface $migration Migration
     * @param string $direction Direction
     * @param string $startTime Start Time
     * @param string $endTime End Time
     * @return $this
     */
    public function migrated(MigrationInterface $migration, string $direction, string $startTime, string $endTime);

    /**
     * Toggle a migration breakpoint.
     *
     * @param MigrationInterface $migration Migration
     * @return $this
     */
    public function toggleBreakpoint(MigrationInterface $migration);

    /**
     * Reset all migration breakpoints.
     *
     * @return int The number of breakpoints reset
     */
    public function resetAllBreakpoints(): int;

    /**
     * Set a migration breakpoint.
     *
     * @param MigrationInterface $migration The migration target for the breakpoint set
     * @return $this
     */
    public function setBreakpoint(MigrationInterface $migration);

    /**
     * Unset a migration breakpoint.
     *
     * @param MigrationInterface $migration The migration target for the breakpoint unset
     * @return $this
     */
    public function unsetBreakpoint(MigrationInterface $migration);

    /**
     * Creates the schema table.
     */
    public function createSchemaTable(): void;

    /**
     * Returns the adapter type.
     */
    public function getAdapterType(): string;

    /**
     * Initializes the database connection.
     *
     * @throws RuntimeException when the requested database driver is not installed
     */
    public function connect(): void;

    /**
     * Closes the database connection.
     */
    public function disconnect(): void;

    /**
     * Does the adapter support transactions?
     */
    public function hasTransactions(): bool;

    /**
     * Begin a transaction.
     */
    public function beginTransaction(): void;

    /**
     * Commit a transaction.
     */
    public function commitTransaction(): void;

    /**
     * Rollback a transaction.
     */
    public function rollbackTransaction(): void;

    /**
     * Executes a SQL statement and returns the number of affected rows.
     *
     * @param string $sql SQL
     * @param array<int|string, mixed> $params parameters to use for prepared query
     */
    public function execute(string $sql, array $params = []): int;

    /**
     * Function to be called before executing any migration actions.
     *
     * @param AlterTable[][] $updateSequences List of update sequences to be executed
     * @return array<string, mixed>
     */
    public function preExecuteActions(array $updateSequences): array;

    /**
     * Executes a list of migration actions for the given table.
     *
     * @param Table $table The table to execute the actions for
     * @param Action[] $actions The table to execute the actions for
     */
    public function executeActions(Table $table, array $actions): void;

    /**
     * Function to be called after executing any migration actions.
     *
     * @param array<int, string> $tableNames List of table names that were affected by the actions
     * @param array<string, mixed> $preOptions Options that were set before executing the actions
     */
    public function postExecuteActions(array $tableNames, array $preOptions): void;

    /**
     * Executes a SQL statement.
     *
     * The return type depends on the underlying adapter being used.
     *
     * @param string $sql SQL
     * @param array<int|string, mixed> $params parameters to use for prepared query
     */
    public function query(string $sql, array $params = []): mixed;

    /**
     * Executes a query and returns only one row as an array.
     *
     * @param string $sql SQL
     * @return array<string, mixed>|false
     */
    public function fetchRow(string $sql): array|false;

    /**
     * Executes a query and returns an array of rows.
     *
     * @param string $sql SQL
     * @return array<string, mixed>
     */
    public function fetchAll(string $sql): array;

    /**
     * Inserts data into a table.
     *
     * @param Table $table Table where to insert data
     * @param array<string, mixed> $row Row
     */
    public function insert(Table $table, array $row): void;

    /**
     * Inserts data into a table in a bulk.
     *
     * @param Table $table Table where to insert data
     * @param array<int, array<string, mixed>> $rows Rows
     */
    public function bulkinsert(Table $table, array $rows): void;

    /**
     * Quotes a table name for use in a query.
     *
     * @param string $tableName Table name
     */
    public function quoteTableName(string $tableName): string;

    /**
     * Quotes a column name for use in a query.
     *
     * @param string $columnName Table name
     */
    public function quoteColumnName(string $columnName): string;

    /**
     * Checks to see if a table exists.
     *
     * @param string $tableName Table name
     */
    public function hasTable(string $tableName): bool;

    /**
     * Creates the specified database table.
     *
     * @param Table $table Table
     * @param Column[] $columns List of columns in the table
     * @param Index[] $indexes List of indexes for the table
     */
    public function createTable(Table $table, array $columns = [], array $indexes = []): void;

    /**
     * Truncates the specified table.
     *
     * @param string $tableName Table name
     */
    public function truncateTable(string $tableName): void;

    /**
     * Returns table columns.
     *
     * @param string $tableName Table name
     * @return Column[]
     */
    public function getColumns(string $tableName): array;

    /**
     * Checks to see if a column exists.
     *
     * @param string $tableName Table name
     * @param string $columnName Column name
     */
    public function hasColumn(string $tableName, string $columnName): bool;

    /**
     * Checks to see if an index exists.
     *
     * @param string $tableName Table name
     * @param string|string[] $columns Column(s)
     */
    public function hasIndex(string $tableName, array|string $columns): bool;

    /**
     * Checks to see if an index specified by name exists.
     *
     * @param string $tableName Table name
     * @param string $indexName Index name
     */
    public function hasIndexByName(string $tableName, string $indexName): bool;

    /**
     * Checks to see if the specified primary key exists.
     *
     * @param string $tableName Table name
     * @param string|string[] $columns Column(s)
     * @param null|string $constraint Constraint name
     */
    public function hasPrimaryKey(string $tableName, array|string $columns, ?string $constraint = null): bool;

    /**
     * Checks to see if a foreign key exists.
     *
     * @param string $tableName Table name
     * @param string|string[] $columns Column(s)
     * @param null|string $constraint Constraint name
     */
    public function hasForeignKey(string $tableName, array|string $columns, ?string $constraint = null): bool;

    /**
     * Returns an array of the supported Phinx column types.
     *
     * @return string[]
     */
    public function getColumnTypes(): array;

    /**
     * Checks that the given column is of a supported type.
     *
     * @param Column $column Column
     */
    public function isValidColumnType(Column $column): bool;

    /**
     * Converts the Phinx logical type to the adapter's SQL type.
     *
     * @param Literal|string $type Type
     * @param null|int $limit Limit
     * @return array<string, mixed>
     */
    public function getSqlType(Literal|string $type, ?int $limit = null): array;

    /**
     * Creates a new database.
     *
     * @param string $name Database Name
     * @param array<string, mixed> $options Options
     */
    public function createDatabase(string $name, array $options = []): void;

    /**
     * Checks to see if a database exists.
     *
     * @param string $name Database Name
     */
    public function hasDatabase(string $name): bool;

    /**
     * Drops the specified database.
     *
     * @param string $name Database Name
     */
    public function dropDatabase(string $name): void;

    /**
     * Creates the specified schema or throws an exception
     * if there is no support for it.
     *
     * @param string $schemaName Schema Name
     */
    public function createSchema(string $schemaName = 'public'): void;

    /**
     * Drops the specified schema table or throws an exception
     * if there is no support for it.
     *
     * @param string $schemaName Schema name
     */
    public function dropSchema(string $schemaName): void;

    /**
     * Cast a value to a boolean appropriate for the adapter.
     *
     * @param mixed $value The value to be cast
     */
    public function castToBool(mixed $value): mixed;
}
