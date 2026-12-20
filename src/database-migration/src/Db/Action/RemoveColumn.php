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
class RemoveColumn extends Action
{
    /**
     * The column to be removed.
     */
    protected Column $column;

    /**
     * Constructor.
     *
     * @param Table $table The table where the column is
     * @param Column $column The column to be removed
     */
    public function __construct(Table $table, Column $column)
    {
        parent::__construct($table);
        $this->column = $column;
    }

    /**
     * Creates a new RemoveColumn object after assembling the
     * passed arguments.
     *
     * @param Table $table The table where the column is
     * @param string $columnName The name of the column to drop
     */
    public static function build(Table $table, string $columnName): static
    {
        $column = new Column();
        $column->setName($columnName);

        return new static($table, $column);
    }

    /**
     * Returns the column to be dropped.
     */
    public function getColumn(): Column
    {
        return $this->column;
    }
}
