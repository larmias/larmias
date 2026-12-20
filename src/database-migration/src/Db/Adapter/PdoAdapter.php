<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Db\Adapter;

use BadMethodCallException;
use DateTimeInterface;
use InvalidArgumentException;
use Larmias\Database\Migration\Config\Config;
use Larmias\Database\Migration\Db\Action\AddColumn;
use Larmias\Database\Migration\Db\Action\AddForeignKey;
use Larmias\Database\Migration\Db\Action\AddIndex;
use Larmias\Database\Migration\Db\Action\ChangeColumn;
use Larmias\Database\Migration\Db\Action\ChangeComment;
use Larmias\Database\Migration\Db\Action\ChangePrimaryKey;
use Larmias\Database\Migration\Db\Action\DropForeignKey;
use Larmias\Database\Migration\Db\Action\DropIndex;
use Larmias\Database\Migration\Db\Action\DropTable;
use Larmias\Database\Migration\Db\Action\RemoveColumn;
use Larmias\Database\Migration\Db\Action\RenameColumn;
use Larmias\Database\Migration\Db\Action\RenameTable;
use Larmias\Database\Migration\Db\Table as DbTable;
use Larmias\Database\Migration\Db\Table\Column;
use Larmias\Database\Migration\Db\Table\ForeignKey;
use Larmias\Database\Migration\Db\Table\Index;
use Larmias\Database\Migration\Db\Table\Table;
use Larmias\Database\Migration\Db\Util\AlterInstructions;
use Larmias\Database\Migration\Migration\MigrationInterface;
use Larmias\Database\Migration\Util\Literal;
use PDO;
use PDOException;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\Console\Output\OutputInterface;
use UnexpectedValueException;

/**
 * Phinx PDO Adapter.
 */
abstract class PdoAdapter extends AbstractAdapter implements DirectActionInterface
{
    protected ?PDO $connection = null;

    public function setOptions(array $options): AdapterInterface
    {
        parent::setOptions($options);

        if (isset($options['connection'])) {
            $this->setConnection($options['connection']);
        }

        return $this;
    }

    /**
     * Sets the database connection.
     *
     * @param PDO $connection Connection
     */
    public function setConnection(PDO $connection): AdapterInterface
    {
        $this->connection = $connection;

        // Create the schema table if it doesn't already exist
        if (! $this->hasTable($this->getSchemaTableName())) {
            $this->createSchemaTable();
        } else {
            $table = new DbTable($this->getSchemaTableName(), [], $this);
            if (! $table->hasColumn('migration_name')) {
                $table
                    ->addColumn(
                        'migration_name',
                        'string',
                        ['limit' => 100, 'after' => 'version', 'default' => null, 'null' => true],
                    )
                    ->save();
            }
            if (! $table->hasColumn('breakpoint')) {
                $table
                    ->addColumn('breakpoint', 'boolean', ['default' => false, 'null' => false])
                    ->save();
            }
        }

        return $this;
    }

    /**
     * Gets the database connection.
     */
    public function getConnection(): PDO
    {
        if ($this->connection === null) {
            $this->connect();
        }

        return $this->connection;
    }

    abstract public function connect(): void;

    abstract public function disconnect(): void;

    /**
     * @param array<int|string, mixed> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        $sql = rtrim($sql, "; \t\n\r\0\x0B");
        $this->verboseLog($sql . ';');

        if ($this->isDryRunEnabled()) {
            return 0;
        }

        if (empty($params)) {
            return $this->getConnection()->exec($sql);
        }

        $stmt = $this->getConnection()->prepare($sql);
        $result = $stmt->execute($params);

        return $result ? $stmt->rowCount() : $result;
    }

    /**
     * Executes a query and returns PDOStatement.
     *
     * @param string $sql SQL
     * @param array<int|string, mixed> $params
     */
    public function query(string $sql, array $params = []): mixed
    {
        if (empty($params)) {
            return $this->getConnection()->query($sql);
        }
        $stmt = $this->getConnection()->prepare($sql);
        $result = $stmt->execute($params);

        return $result ? $stmt : false;
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchRow(string $sql): array|false
    {
        return $this->query($sql)->fetch();
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchAll(string $sql): array
    {
        return $this->query($sql)->fetchAll();
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(Table $table, array $row): void
    {
        $sql = sprintf(
            'INSERT INTO %s ',
            $this->quoteTableName($table->getName()),
        );
        $columns = array_keys($row);
        $sql .= '(' . implode(', ', array_map([$this, 'quoteColumnName'], $columns)) . ') ' . $this->getInsertOverride() . 'VALUES ';

        foreach ($row as $column => $value) {
            if (is_bool($value)) {
                $row[$column] = $this->castToBool($value);
            }
        }

        if ($this->isDryRunEnabled()) {
            $sql .= '(' . implode(', ', array_map([$this, 'quoteValue'], $row)) . ');';
            $this->output->writeln($sql);
        } else {
            $sql .= '(';
            $values = [];
            foreach ($row as $value) {
                $values[] = $value instanceof Literal ? (string) $value : '?';
            }
            $params = [];
            $this->getInsertParameters($params, $row);
            $sql .= implode(', ', $values) . ')';
            $stmt = $this->getConnection()->prepare($sql);
            $stmt->execute($params);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    public function bulkinsert(Table $table, array $rows): void
    {
        $sql = sprintf(
            'INSERT INTO %s ',
            $this->quoteTableName($table->getName()),
        );
        $current = current($rows);
        $keys = array_keys($current);
        $sql .= '(' . implode(', ', array_map([$this, 'quoteColumnName'], $keys)) . ') ' . $this->getInsertOverride() . 'VALUES ';

        if ($this->isDryRunEnabled()) {
            $values = array_map(function ($row) {
                return '(' . implode(', ', array_map([$this, 'quoteValue'], $row)) . ')';
            }, $rows);
            $sql .= implode(', ', $values) . ';';
            $this->output->writeln($sql);
        } else {
            $queries = [];
            foreach ($rows as $row) {
                $values = [];
                foreach ($row as $value) {
                    $values[] = $value instanceof Literal ? (string) $value : '?';
                }
                $queries[] = '(' . implode(', ', $values) . ')';
            }
            $sql .= implode(',', $queries);
            $stmt = $this->getConnection()->prepare($sql);

            $params = [];
            foreach ($rows as $row) {
                $this->getInsertParameters($params, $row);
            }

            $stmt->execute($params);
        }
    }

    public function getVersions(): array
    {
        $rows = $this->getVersionLog();

        return array_keys($rows);
    }

    /**
     * @throws RuntimeException
     */
    public function getVersionLog(): array
    {
        $result = [];

        switch ($this->options['version_order']) {
            case Config::VERSION_ORDER_CREATION_TIME:
                $orderBy = 'version ASC';
                break;
            case Config::VERSION_ORDER_EXECUTION_TIME:
                $orderBy = 'start_time ASC, version ASC';
                break;
            default:
                throw new RuntimeException('Invalid version_order configuration option');
        }

        // This will throw an exception if doing a --dry-run without any migrations as the version table
        // does not exist, so in that case, we can just expect to trivially return empty set
        try {
            $rows = $this->fetchAll(sprintf('SELECT * FROM %s ORDER BY %s', $this->quoteTableName($this->getSchemaTableName()), $orderBy));
        } catch (PDOException $e) {
            if (! $this->isDryRunEnabled()) {
                throw $e;
            }
            $rows = [];
        }

        foreach ($rows as $version) {
            $result[(int) $version['version']] = $version;
        }

        return $result;
    }

    public function migrated(MigrationInterface $migration, string $direction, string $startTime, string $endTime): AdapterInterface
    {
        if (strcasecmp($direction, MigrationInterface::UP) === 0) {
            // up
            $sql = sprintf(
                "INSERT INTO %s (%s, %s, %s, %s, %s) VALUES ('%s', '%s', '%s', '%s', %s);",
                $this->quoteTableName($this->getSchemaTableName()),
                $this->quoteColumnName('version'),
                $this->quoteColumnName('migration_name'),
                $this->quoteColumnName('start_time'),
                $this->quoteColumnName('end_time'),
                $this->quoteColumnName('breakpoint'),
                $migration->getVersion(),
                substr($migration->getName(), 0, 100),
                $startTime,
                $endTime,
                $this->castToBool(false),
            );

            $this->execute($sql);
        } else {
            // down
            $sql = sprintf(
                "DELETE FROM %s WHERE %s = '%s'",
                $this->quoteTableName($this->getSchemaTableName()),
                $this->quoteColumnName('version'),
                $migration->getVersion(),
            );

            $this->execute($sql);
        }

        return $this;
    }

    public function toggleBreakpoint(MigrationInterface $migration): AdapterInterface
    {
        $this->query(
            sprintf(
                'UPDATE %1$s SET %2$s = CASE %2$s WHEN %3$s THEN %4$s ELSE %3$s END, %7$s = %7$s WHERE %5$s = \'%6$s\';',
                $this->quoteTableName($this->getSchemaTableName()),
                $this->quoteColumnName('breakpoint'),
                $this->castToBool(true),
                $this->castToBool(false),
                $this->quoteColumnName('version'),
                $migration->getVersion(),
                $this->quoteColumnName('start_time'),
            ),
        );

        return $this;
    }

    public function resetAllBreakpoints(): int
    {
        return $this->execute(
            sprintf(
                'UPDATE %1$s SET %2$s = %3$s, %4$s = %4$s WHERE %2$s <> %3$s;',
                $this->quoteTableName($this->getSchemaTableName()),
                $this->quoteColumnName('breakpoint'),
                $this->castToBool(false),
                $this->quoteColumnName('start_time'),
            ),
        );
    }

    public function setBreakpoint(MigrationInterface $migration): AdapterInterface
    {
        $this->markBreakpoint($migration, true);

        return $this;
    }

    public function unsetBreakpoint(MigrationInterface $migration): AdapterInterface
    {
        $this->markBreakpoint($migration, false);

        return $this;
    }

    /**
     * @throws BadMethodCallException
     */
    public function createSchema(string $schemaName = 'public'): void
    {
        throw new BadMethodCallException('Creating a schema is not supported');
    }

    /**
     * @throws BadMethodCallException
     */
    public function dropSchema(string $name): void
    {
        throw new BadMethodCallException('Dropping a schema is not supported');
    }

    public function getColumnTypes(): array
    {
        return [
            'string',
            'char',
            'text',
            'tinyinteger',
            'smallinteger',
            'integer',
            'biginteger',
            'bit',
            'float',
            'decimal',
            'double',
            'datetime',
            'timestamp',
            'time',
            'date',
            'blob',
            'binary',
            'varbinary',
            'boolean',
            'uuid',
            // Geospatial data types
            'geometry',
            'point',
            'linestring',
            'polygon',
        ];
    }

    public function castToBool($value): mixed
    {
        return (bool) $value ? 1 : 0;
    }

    /**
     * Retrieve a database connection attribute.
     *
     * @see https://php.net/manual/en/pdo.getattribute.php
     * @param int $attribute One of the PDO::ATTR_* constants
     */
    public function getAttribute(int $attribute): mixed
    {
        return $this->connection->getAttribute($attribute);
    }

    public function addColumn(Table $table, Column $column): void
    {
        $instructions = $this->getAddColumnInstructions($table, $column);
        $this->executeAlterSteps($table->getName(), $instructions);
    }

    public function renameColumn(string $tableName, string $columnName, string $newColumnName): void
    {
        $instructions = $this->getRenameColumnInstructions($tableName, $columnName, $newColumnName);
        $this->executeAlterSteps($tableName, $instructions);
    }

    public function changeColumn(string $tableName, string $columnName, Column $newColumn): void
    {
        $instructions = $this->getChangeColumnInstructions($tableName, $columnName, $newColumn);
        $this->executeAlterSteps($tableName, $instructions);
    }

    public function dropColumn(string $tableName, string $columnName): void
    {
        $instructions = $this->getDropColumnInstructions($tableName, $columnName);
        $this->executeAlterSteps($tableName, $instructions);
    }

    public function addIndex(Table $table, Index $index): void
    {
        $instructions = $this->getAddIndexInstructions($table, $index);
        $this->executeAlterSteps($table->getName(), $instructions);
    }

    public function dropIndex(string $tableName, $columns): void
    {
        $instructions = $this->getDropIndexByColumnsInstructions($tableName, $columns);
        $this->executeAlterSteps($tableName, $instructions);
    }

    public function dropIndexByName(string $tableName, string $indexName): void
    {
        $instructions = $this->getDropIndexByNameInstructions($tableName, $indexName);
        $this->executeAlterSteps($tableName, $instructions);
    }

    public function addForeignKey(Table $table, ForeignKey $foreignKey): void
    {
        $instructions = $this->getAddForeignKeyInstructions($table, $foreignKey);
        $this->executeAlterSteps($table->getName(), $instructions);
    }

    public function dropForeignKey(string $tableName, array $columns, ?string $constraint = null): void
    {
        if ($constraint) {
            $instructions = $this->getDropForeignKeyInstructions($tableName, $constraint);
        } else {
            $instructions = $this->getDropForeignKeyByColumnsInstructions($tableName, $columns);
        }

        $this->executeAlterSteps($tableName, $instructions);
    }

    public function dropTable(string $tableName): void
    {
        $instructions = $this->getDropTableInstructions($tableName);
        $this->executeAlterSteps($tableName, $instructions);
    }

    public function renameTable(string $tableName, string $newTableName): void
    {
        $instructions = $this->getRenameTableInstructions($tableName, $newTableName);
        $this->executeAlterSteps($tableName, $instructions);
    }

    public function changePrimaryKey(Table $table, $newColumns): void
    {
        $instructions = $this->getChangePrimaryKeyInstructions($table, $newColumns);
        $this->executeAlterSteps($table->getName(), $instructions);
    }

    public function changeComment(Table $table, $newComment): void
    {
        $instructions = $this->getChangeCommentInstructions($table, $newComment);
        $this->executeAlterSteps($table->getName(), $instructions);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function executeActions(Table $table, array $actions): void
    {
        $instructions = new AlterInstructions();

        foreach ($actions as $action) {
            switch (true) {
                case $action instanceof AddColumn:
                    /* @var \Larmias\Database\Migration\Db\Action\AddColumn $action */
                    $instructions->merge($this->getAddColumnInstructions($table, $action->getColumn()));
                    break;
                case $action instanceof AddIndex:
                    /* @var \Larmias\Database\Migration\Db\Action\AddIndex $action */
                    $instructions->merge($this->getAddIndexInstructions($table, $action->getIndex()));
                    break;
                case $action instanceof AddForeignKey:
                    /* @var \Larmias\Database\Migration\Db\Action\AddForeignKey $action */
                    $instructions->merge($this->getAddForeignKeyInstructions($table, $action->getForeignKey()));
                    break;
                case $action instanceof ChangeColumn:
                    /* @var \Larmias\Database\Migration\Db\Action\ChangeColumn $action */
                    $instructions->merge($this->getChangeColumnInstructions(
                        $table->getName(),
                        $action->getColumnName(),
                        $action->getColumn(),
                    ));
                    break;
                case $action instanceof DropForeignKey && ! $action->getForeignKey()->getConstraint():
                    /* @var \Larmias\Database\Migration\Db\Action\DropForeignKey $action */
                    $instructions->merge($this->getDropForeignKeyByColumnsInstructions(
                        $table->getName(),
                        $action->getForeignKey()->getColumns(),
                    ));
                    break;
                case $action instanceof DropForeignKey && $action->getForeignKey()->getConstraint():
                    /* @var \Larmias\Database\Migration\Db\Action\DropForeignKey $action */
                    $instructions->merge($this->getDropForeignKeyInstructions(
                        $table->getName(),
                        $action->getForeignKey()->getConstraint(),
                    ));
                    break;
                case $action instanceof DropIndex && $action->getIndex()->getName() !== null:
                    /* @var \Larmias\Database\Migration\Db\Action\DropIndex $action */
                    $instructions->merge($this->getDropIndexByNameInstructions(
                        $table->getName(),
                        $action->getIndex()->getName(),
                    ));
                    break;
                case $action instanceof DropIndex && $action->getIndex()->getName() == null:
                    /* @var \Larmias\Database\Migration\Db\Action\DropIndex $action */
                    $instructions->merge($this->getDropIndexByColumnsInstructions(
                        $table->getName(),
                        $action->getIndex()->getColumns(),
                    ));
                    break;
                case $action instanceof DropTable:
                    /* @var \Larmias\Database\Migration\Db\Action\DropTable $action */
                    $instructions->merge($this->getDropTableInstructions(
                        $table->getName(),
                    ));
                    break;
                case $action instanceof RemoveColumn:
                    /* @var \Larmias\Database\Migration\Db\Action\RemoveColumn $action */
                    $instructions->merge($this->getDropColumnInstructions(
                        $table->getName(),
                        $action->getColumn()->getName(),
                    ));
                    break;
                case $action instanceof RenameColumn:
                    /* @var \Larmias\Database\Migration\Db\Action\RenameColumn $action */
                    $instructions->merge($this->getRenameColumnInstructions(
                        $table->getName(),
                        $action->getColumn()->getName(),
                        $action->getNewName(),
                    ));
                    break;
                case $action instanceof RenameTable:
                    /* @var \Larmias\Database\Migration\Db\Action\RenameTable $action */
                    $instructions->merge($this->getRenameTableInstructions(
                        $table->getName(),
                        $action->getNewName(),
                    ));
                    break;
                case $action instanceof ChangePrimaryKey:
                    /* @var \Larmias\Database\Migration\Db\Action\ChangePrimaryKey $action */
                    $instructions->merge($this->getChangePrimaryKeyInstructions(
                        $table,
                        $action->getNewColumns(),
                    ));
                    break;
                case $action instanceof ChangeComment:
                    /* @var \Larmias\Database\Migration\Db\Action\ChangeComment $action */
                    $instructions->merge($this->getChangeCommentInstructions(
                        $table,
                        $action->getNewComment(),
                    ));
                    break;
                default:
                    throw new InvalidArgumentException(
                        sprintf("Don't know how to execute action: '%s'", get_class($action)),
                    );
            }
        }

        $this->executeAlterSteps($table->getName(), $instructions);
    }

    /**
     * Writes a message to stdout if verbose output is on.
     *
     * @param string $message The message to show
     */
    protected function verboseLog(string $message): void
    {
        if (
            ! $this->isDryRunEnabled()
             && $this->getOutput()->getVerbosity() < OutputInterface::VERBOSITY_VERY_VERBOSE
        ) {
            return;
        }

        $this->getOutput()->writeln($message);
    }

    /**
     * Create PDO connection.
     *
     * @param string $dsn Connection string
     * @param null|string $username Database username
     * @param null|string $password Database password
     * @param array<int, mixed> $options Connection options
     */
    protected function createPdoConnection(
        string $dsn,
        ?string $username = null,
        #[SensitiveParameter]
        ?string $password = null,
        array $options = [],
    ): PDO {
        $adapterOptions = $this->getOptions() + [
            'attr_errmode' => PDO::ERRMODE_EXCEPTION,
        ];

        try {
            $db = new PDO($dsn, $username, $password, $options);

            foreach ($adapterOptions as $key => $option) {
                if (strpos($key, 'attr_') === 0) {
                    $pdoConstant = '\PDO::' . strtoupper($key);
                    if (! defined($pdoConstant)) {
                        throw new UnexpectedValueException('Invalid PDO attribute: ' . $key . ' (' . $pdoConstant . ')');
                    }
                    $db->setAttribute(constant($pdoConstant), $option);
                }
            }
        } catch (PDOException $e) {
            throw new InvalidArgumentException(sprintf(
                'There was a problem connecting to the database: %s',
                $e->getMessage(),
            ), 0, $e);
        }

        return $db;
    }

    /**
     * Get the parameters array for prepared insert statement.
     *
     * @param array<int|string, mixed> $params Parameters array to be filled
     * @param array<string, mixed> $row Row to be inserted into DB
     */
    protected function getInsertParameters(array &$params, array $row): void
    {
        foreach ($row as $value) {
            if ($value instanceof Literal) {
                continue;
            }
            if ($value instanceof DateTimeInterface) {
                $params[] = $value->format('Y-m-d H:i:s');
            } elseif (is_bool($value)) {
                $params[] = $this->castToBool($value);
            } else {
                $params[] = $value;
            }
        }
    }

    /**
     * Quotes a database value.
     *
     * @param mixed $value The value to quote
     */
    protected function quoteValue(mixed $value): mixed
    {
        if (is_numeric($value)) {
            return $value;
        }

        if (is_bool($value)) {
            return $this->castToBool($value);
        }

        if ($value === null) {
            return 'null';
        }

        if ($value instanceof Literal) {
            return (string) $value;
        }

        if ($value instanceof DateTimeInterface) {
            $value = $value->format('Y-m-d H:i:s');
        }

        return $this->getConnection()->quote($value);
    }

    /**
     * Quotes a database string.
     *
     * @param string $value The string to quote
     */
    protected function quoteString(string $value): string
    {
        return $this->getConnection()->quote($value);
    }

    /**
     * Returns override clause for insert operations, to be befort `VALUES` keyword.
     */
    protected function getInsertOverride(): string
    {
        return '';
    }

    /**
     * Mark a migration breakpoint.
     *
     * @param MigrationInterface $migration The migration target for the breakpoint
     * @param bool $state The required state of the breakpoint
     */
    protected function markBreakpoint(MigrationInterface $migration, bool $state): AdapterInterface
    {
        $this->query(
            sprintf(
                'UPDATE %1$s SET %2$s = %3$s, %4$s = %4$s WHERE %5$s = \'%6$s\';',
                $this->quoteTableName($this->getSchemaTableName()),
                $this->quoteColumnName('breakpoint'),
                $this->castToBool($state),
                $this->quoteColumnName('start_time'),
                $this->quoteColumnName('version'),
                $migration->getVersion(),
            ),
        );

        return $this;
    }

    /**
     * Get the definition for a `DEFAULT` statement.
     *
     * @param mixed $default Default value
     * @param null|Literal|string $columnType Column type
     */
    protected function getDefaultValueDefinition(mixed $default, Literal|string|null $columnType = null): string
    {
        $datetimeTypes = [
            static::PHINX_TYPE_DATETIME,
            static::PHINX_TYPE_TIMESTAMP,
            static::PHINX_TYPE_TIME,
            static::PHINX_TYPE_DATE,
        ];

        if ($default instanceof Literal) {
            $default = (string) $default;
        } elseif (is_string($default) && (! in_array($columnType, $datetimeTypes) || ! preg_match('/^(CURRENT_(TIMESTAMP|TIME|DATE))|(NOW)(\(\d*\))?$/i', $default))) {
            // Ensure a defaults of CURRENT_TIMESTAMP(3) is not quoted.
            $default = $this->getConnection()->quote($default);
        } elseif (is_bool($default)) {
            $default = $this->castToBool($default);
        } elseif ($default !== null && (string) $columnType === static::PHINX_TYPE_BOOLEAN) {
            $default = $this->castToBool((bool) $default);
        }

        return isset($default) ? " DEFAULT {$default}" : '';
    }

    /**
     * Executes all the ALTER TABLE instructions passed for the given table.
     *
     * @param string $tableName The table name to use in the ALTER statement
     * @param AlterInstructions $instructions The object containing the alter sequence
     */
    protected function executeAlterSteps(string $tableName, AlterInstructions $instructions): void
    {
        $alter = sprintf('ALTER TABLE %s %%s', $this->quoteTableName($tableName));
        $instructions->execute($alter, [$this, 'execute']);
    }

    /**
     * Returns the instructions to add the specified column to a database table.
     *
     * @param Table $table Table
     * @param Column $column Column
     */
    abstract protected function getAddColumnInstructions(Table $table, Column $column): AlterInstructions;

    /**
     * Returns the instructions to rename the specified column.
     *
     * @param string $tableName Table name
     * @param string $columnName Column Name
     * @param string $newColumnName New Column Name
     */
    abstract protected function getRenameColumnInstructions(string $tableName, string $columnName, string $newColumnName): AlterInstructions;

    /**
     * Returns the instructions to change a table column type.
     *
     * @param string $tableName Table name
     * @param string $columnName Column Name
     * @param Column $newColumn New Column
     */
    abstract protected function getChangeColumnInstructions(string $tableName, string $columnName, Column $newColumn): AlterInstructions;

    /**
     * Returns the instructions to drop the specified column.
     *
     * @param string $tableName Table name
     * @param string $columnName Column Name
     */
    abstract protected function getDropColumnInstructions(string $tableName, string $columnName): AlterInstructions;

    /**
     * Returns the instructions to add the specified index to a database table.
     *
     * @param Table $table Table
     * @param Index $index Index
     */
    abstract protected function getAddIndexInstructions(Table $table, Index $index): AlterInstructions;

    /**
     * Returns the instructions to drop the specified index from a database table.
     *
     * @param string $tableName The name of of the table where the index is
     * @param string|string[] $columns Column(s)
     */
    abstract protected function getDropIndexByColumnsInstructions(string $tableName, array|string $columns): AlterInstructions;

    /**
     * Returns the instructions to drop the index specified by name from a database table.
     *
     * @param string $tableName The table name whe the index is
     * @param string $indexName The name of the index
     */
    abstract protected function getDropIndexByNameInstructions(string $tableName, string $indexName): AlterInstructions;

    /**
     * Returns the instructions to adds the specified foreign key to a database table.
     *
     * @param Table $table The table to add the constraint to
     * @param ForeignKey $foreignKey The foreign key to add
     */
    abstract protected function getAddForeignKeyInstructions(Table $table, ForeignKey $foreignKey): AlterInstructions;

    /**
     * Returns the instructions to drop the specified foreign key from a database table.
     *
     * @param string $tableName The table where the foreign key constraint is
     * @param string $constraint Constraint name
     */
    abstract protected function getDropForeignKeyInstructions(string $tableName, string $constraint): AlterInstructions;

    /**
     * Returns the instructions to drop the specified foreign key from a database table.
     *
     * @param string $tableName The table where the foreign key constraint is
     * @param string[] $columns The list of column names
     */
    abstract protected function getDropForeignKeyByColumnsInstructions(string $tableName, array $columns): AlterInstructions;

    /**
     * Returns the instructions to drop the specified database table.
     *
     * @param string $tableName Table name
     */
    abstract protected function getDropTableInstructions(string $tableName): AlterInstructions;

    /**
     * Returns the instructions to rename the specified database table.
     *
     * @param string $tableName Table name
     * @param string $newTableName New Name
     */
    abstract protected function getRenameTableInstructions(string $tableName, string $newTableName): AlterInstructions;

    /**
     * Returns the instructions to change the primary key for the specified database table.
     *
     * @param Table $table Table
     * @param null|string|string[] $newColumns Column name(s) to belong to the primary key, or null to drop the key
     */
    abstract protected function getChangePrimaryKeyInstructions(Table $table, array|string|null $newColumns): AlterInstructions;

    /**
     * Returns the instruction to change the comment for the specified database table.
     *
     * @param Table $table Table
     * @param null|string $newComment New comment string, or null to drop the comment
     */
    abstract protected function getChangeCommentInstructions(Table $table, ?string $newComment): AlterInstructions;
}
