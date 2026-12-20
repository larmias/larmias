<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Db\Adapter;

use Larmias\Database\Migration\Db\Table\Column;
use Larmias\Database\Migration\Db\Table\ForeignKey;
use Larmias\Database\Migration\Db\Table\Index;
use Larmias\Database\Migration\Db\Table\Table;

/**
 * Represents an adapter that is capable of directly executing alter
 * instructions, without having to plan them first.
 */
interface DirectActionInterface
{
    /**
     * Renames the specified database table.
     *
     * @param string $tableName Table name
     * @param string $newName New Name
     */
    public function renameTable(string $tableName, string $newName): void;

    /**
     * Drops the specified database table.
     *
     * @param string $tableName Table name
     */
    public function dropTable(string $tableName): void;

    /**
     * Changes the primary key of the specified database table.
     *
     * @param Table $table Table
     * @param null|string|string[] $newColumns Column name(s) to belong to the primary key, or null to drop the key
     */
    public function changePrimaryKey(Table $table, array|string|null $newColumns): void;

    /**
     * Changes the comment of the specified database table.
     *
     * @param Table $table Table
     * @param null|string $newComment New comment string, or null to drop the comment
     */
    public function changeComment(Table $table, ?string $newComment): void;

    /**
     * Adds the specified column to a database table.
     *
     * @param Table $table Table
     * @param Column $column Column
     */
    public function addColumn(Table $table, Column $column): void;

    /**
     * Renames the specified column.
     *
     * @param string $tableName Table name
     * @param string $columnName Column Name
     * @param string $newColumnName New Column Name
     */
    public function renameColumn(string $tableName, string $columnName, string $newColumnName): void;

    /**
     * Change a table column type.
     *
     * @param string $tableName Table name
     * @param string $columnName Column Name
     * @param Column $newColumn New Column
     */
    public function changeColumn(string $tableName, string $columnName, Column $newColumn): void;

    /**
     * Drops the specified column.
     *
     * @param string $tableName Table name
     * @param string $columnName Column Name
     */
    public function dropColumn(string $tableName, string $columnName): void;

    /**
     * Adds the specified index to a database table.
     *
     * @param Table $table Table
     * @param Index $index Index
     */
    public function addIndex(Table $table, Index $index): void;

    /**
     * Drops the specified index from a database table.
     *
     * @param string $tableName the name of the table
     * @param string|string[] $columns Column(s)
     */
    public function dropIndex(string $tableName, array|string $columns): void;

    /**
     * Drops the index specified by name from a database table.
     *
     * @param string $tableName The table name where the index is
     * @param string $indexName The name of the index
     */
    public function dropIndexByName(string $tableName, string $indexName): void;

    /**
     * Adds the specified foreign key to a database table.
     *
     * @param Table $table The table to add the foreign key to
     * @param ForeignKey $foreignKey The foreign key to add
     */
    public function addForeignKey(Table $table, ForeignKey $foreignKey): void;

    /**
     * Drops the specified foreign key from a database table.
     *
     * @param string $tableName The table to drop the foreign key from
     * @param string[] $columns Column(s)
     * @param null|string $constraint Constraint name
     */
    public function dropForeignKey(string $tableName, array $columns, ?string $constraint = null): void;
}
