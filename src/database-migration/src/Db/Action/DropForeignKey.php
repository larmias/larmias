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
class DropForeignKey extends Action
{
    /**
     * The foreign key to remove.
     */
    protected ForeignKey $foreignKey;

    /**
     * Constructor.
     *
     * @param Table $table The table to remove the constraint from
     * @param ForeignKey $foreignKey The foreign key to remove
     */
    public function __construct(Table $table, ForeignKey $foreignKey)
    {
        parent::__construct($table);
        $this->foreignKey = $foreignKey;
    }

    /**
     * Creates a new DropForeignKey object after building the ForeignKey
     * definition out of the passed arguments.
     *
     * @param Table $table The table to delete the foreign key from
     * @param string|string[] $columns The columns participating in the foreign key
     * @param null|string $constraint The constraint name
     */
    public static function build(Table $table, array|string $columns, ?string $constraint = null): static
    {
        if (is_string($columns)) {
            $columns = [$columns];
        }

        $foreignKey = new ForeignKey();
        $foreignKey->setColumns($columns);

        if ($constraint) {
            $foreignKey->setConstraint($constraint);
        }

        return new static($table, $foreignKey);
    }

    /**
     * Returns the foreign key to remove.
     */
    public function getForeignKey(): ForeignKey
    {
        return $this->foreignKey;
    }
}
