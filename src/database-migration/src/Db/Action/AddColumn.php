<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Db\Action;

use Larmias\Database\Migration\Db\Table\Column;
use Larmias\Database\Migration\Db\Table\Table;
use Larmias\Database\Migration\Util\Literal;

/**
 * @phpstan-consistent-constructor
 */
class AddColumn extends Action
{
    /**
     * The column to add.
     */
    protected Column $column;

    /**
     * Constructor.
     *
     * @param Table $table The table to add the column to
     * @param Column $column The column to add
     */
    public function __construct(Table $table, Column $column)
    {
        parent::__construct($table);
        $this->column = $column;
    }

    /**
     * Returns a new AddColumn object after assembling the given commands.
     *
     * @param Table $table The table to add the column to
     * @param string $columnName The column name
     * @param Literal|string $type The column type
     * @param array<string, mixed> $options The column options
     */
    public static function build(Table $table, string $columnName, Literal|string $type, array $options = []): static
    {
        $column = new Column();
        $column->setName($columnName);
        $column->setType($type);
        $column->setOptions($options); // map options to column methods

        return new static($table, $column);
    }

    /**
     * Returns the column to be added.
     */
    public function getColumn(): Column
    {
        return $this->column;
    }
}
