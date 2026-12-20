<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Db\Action;

use Larmias\Database\Migration\Db\Table\ForeignKey;
use Larmias\Database\Migration\Db\Table\Table;

/**
 * @phpstan-consistent-constructor
 */
class AddForeignKey extends Action
{
    /**
     * The foreign key to add.
     */
    protected ForeignKey $foreignKey;

    /**
     * Constructor.
     *
     * @param Table $table The table to add the foreign key to
     * @param ForeignKey $fk The foreign key to add
     */
    public function __construct(Table $table, ForeignKey $fk)
    {
        parent::__construct($table);
        $this->foreignKey = $fk;
    }

    /**
     * Creates a new AddForeignKey object after building the foreign key with
     * the passed attributes.
     *
     * @param Table $table The table object to add the foreign key to
     * @param string|string[] $columns The columns for the foreign key
     * @param string|Table $referencedTable The table the foreign key references
     * @param string|string[] $referencedColumns The columns in the referenced table
     * @param array<string, mixed> $options Extra options for the foreign key
     * @param null|string $name The name of the foreign key
     */
    public static function build(Table $table, array|string $columns, string|Table $referencedTable, array|string $referencedColumns = ['id'], array $options = [], ?string $name = null): static
    {
        if (is_string($referencedColumns)) {
            $referencedColumns = [$referencedColumns]; // str to array
        }

        if (is_string($referencedTable)) {
            $referencedTable = new Table($referencedTable);
        }

        $fk = new ForeignKey();
        $fk->setReferencedTable($referencedTable)
            ->setColumns($columns)
            ->setReferencedColumns($referencedColumns)
            ->setOptions($options);

        if ($name !== null) {
            $fk->setConstraint($name);
        }

        return new static($table, $fk);
    }

    /**
     * Returns the foreign key to be added.
     */
    public function getForeignKey(): ForeignKey
    {
        return $this->foreignKey;
    }
}
