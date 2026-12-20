<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Db\Action;

use Larmias\Database\Migration\Db\Table\Column;
use Larmias\Database\Migration\Db\Table\Table;

/**
 * @phpstan-consistent-constructor
 */
class RenameColumn extends Action
{
    /**
     * The column to be renamed.
     */
    protected Column $column;

    /**
     * The new name for the column.
     */
    protected string $newName;

    /**
     * Constructor.
     *
     * @param Table $table The table where the column is
     * @param Column $column The column to be renamed
     * @param string $newName The new name for the column
     */
    public function __construct(Table $table, Column $column, string $newName)
    {
        parent::__construct($table);
        $this->newName = $newName;
        $this->column = $column;
    }

    /**
     * Creates a new RenameColumn object after building the passed
     * arguments.
     *
     * @param Table $table The table where the column is
     * @param string $columnName The name of the column to be changed
     * @param string $newName The new name for the column
     */
    public static function build(Table $table, string $columnName, string $newName): static
    {
        $column = new Column();
        $column->setName($columnName);

        return new static($table, $column, $newName);
    }

    /**
     * Returns the column to be changed.
     */
    public function getColumn(): Column
    {
        return $this->column;
    }

    /**
     * Returns the new name for the column.
     */
    public function getNewName(): string
    {
        return $this->newName;
    }
}
