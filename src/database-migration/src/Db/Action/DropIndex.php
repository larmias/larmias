<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Db\Action;

use Larmias\Database\Migration\Db\Table\Index;
use Larmias\Database\Migration\Db\Table\Table;

/**
 * @phpstan-consistent-constructor
 */
class DropIndex extends Action
{
    /**
     * The index to drop.
     */
    protected Index $index;

    /**
     * Constructor.
     *
     * @param Table $table The table owning the index
     * @param Index $index The index to be dropped
     */
    public function __construct(Table $table, Index $index)
    {
        parent::__construct($table);
        $this->index = $index;
    }

    /**
     * Creates a new DropIndex object after assembling the passed
     * arguments.
     *
     * @param Table $table The table where the index is
     * @param string[] $columns the indexed columns
     */
    public static function build(Table $table, array $columns = []): static
    {
        $index = new Index();
        $index->setColumns($columns);

        return new static($table, $index);
    }

    /**
     * Creates a new DropIndex when the name of the index to drop
     * is known.
     *
     * @param Table $table The table where the index is
     * @param string $name The name of the index
     */
    public static function buildFromName(Table $table, string $name): static
    {
        $index = new Index();
        $index->setName($name);

        return new static($table, $index);
    }

    /**
     * Returns the index to be dropped.
     */
    public function getIndex(): Index
    {
        return $this->index;
    }
}
