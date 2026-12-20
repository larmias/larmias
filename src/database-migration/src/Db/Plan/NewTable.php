<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Db\Plan;

use Larmias\Database\Migration\Db\Table\Column;
use Larmias\Database\Migration\Db\Table\Index;
use Larmias\Database\Migration\Db\Table\Table;

/**
 * Represents the collection of actions for creating a new table.
 */
class NewTable
{
    /**
     * The table to create.
     */
    protected Table $table;

    /**
     * The list of columns to add.
     *
     * @var Column[]
     */
    protected array $columns = [];

    /**
     * The list of indexes to create.
     *
     * @var Index[]
     */
    protected array $indexes = [];

    /**
     * Constructor.
     *
     * @param Table $table The table to create
     */
    public function __construct(Table $table)
    {
        $this->table = $table;
    }

    /**
     * Adds a column to the collection.
     *
     * @param Column $column The column description
     */
    public function addColumn(Column $column): void
    {
        $this->columns[] = $column;
    }

    /**
     * Adds an index to the collection.
     *
     * @param Index $index The index description
     */
    public function addIndex(Index $index): void
    {
        $this->indexes[] = $index;
    }

    /**
     * Returns the table object associated to this collection.
     */
    public function getTable(): Table
    {
        return $this->table;
    }

    /**
     * Returns the columns collection.
     *
     * @return Column[]
     */
    public function getColumns(): array
    {
        return $this->columns;
    }

    /**
     * Returns the indexes collection.
     *
     * @return Index[]
     */
    public function getIndexes(): array
    {
        return $this->indexes;
    }
}
