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
class AddIndex extends Action
{
    /**
     * The index to add to the table.
     */
    protected Index $index;

    /**
     * Constructor.
     *
     * @param Table $table The table to add the index to
     * @param Index $index The index to be added
     */
    public function __construct(Table $table, Index $index)
    {
        parent::__construct($table);
        $this->index = $index;
    }

    /**
     * Creates a new AddIndex object after building the index object with the
     * provided arguments.
     *
     * @param Table $table The table to add the index to
     * @param Index|string|string[] $columns The columns to index
     * @param array<string, mixed> $options Additional options for the index creation
     */
    public static function build(Table $table, array|Index|string $columns, array $options = []): static
    {
        // create a new index object if strings or an array of strings were supplied
        $index = $columns;

        if (! $columns instanceof Index) {
            $index = new Index();

            $index->setColumns($columns);
            $index->setOptions($options);
        }

        return new static($table, $index);
    }

    /**
     * Returns the index to be added.
     */
    public function getIndex(): Index
    {
        return $this->index;
    }
}
