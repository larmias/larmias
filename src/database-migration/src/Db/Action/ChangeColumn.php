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
class ChangeColumn extends Action
{
    /**
     * The column definition.
     */
    protected Column $column;

    /**
     * The name of the column to be changed.
     */
    protected string $columnName;

    /**
     * Constructor.
     *
     * @param Table $table The table to alter
     * @param string $columnName The name of the column to change
     * @param Column $column The column definition
     */
    public function __construct(Table $table, string $columnName, Column $column)
    {
        parent::__construct($table);
        $this->columnName = $columnName;
        $this->column = $column;

        // if the name was omitted use the existing column name
        if ($column->getName() === null || strlen($column->getName()) === 0) {
            $column->setName($columnName);
        }
    }

    /**
     * Creates a new ChangeColumn object after building the column definition
     * out of the provided arguments.
     *
     * @param Table $table The table to alter
     * @param string $columnName The name of the column to change
     * @param Literal|string $type The type of the column
     * @param array<string, mixed> $options Additional options for the column
     */
    public static function build(Table $table, string $columnName, Literal|string $type, array $options = []): static
    {
        $column = new Column();
        $column->setName($columnName);
        $column->setType($type);
        $column->setOptions($options); // map options to column methods

        return new static($table, $columnName, $column);
    }

    /**
     * Returns the name of the column to change.
     */
    public function getColumnName(): string
    {
        return $this->columnName;
    }

    /**
     * Returns the column definition.
     */
    public function getColumn(): Column
    {
        return $this->column;
    }
}
