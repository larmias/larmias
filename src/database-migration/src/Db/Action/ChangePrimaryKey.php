<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Db\Action;

use Larmias\Database\Migration\Db\Table\Table;

class ChangePrimaryKey extends Action
{
    /**
     * The new columns for the primary key.
     *
     * @var null|string|string[]
     */
    protected array|string|null $newColumns = null;

    /**
     * Constructor.
     *
     * @param Table $table The table to be changed
     * @param null|string|string[] $newColumns The new columns for the primary key
     */
    public function __construct(Table $table, array|string|null $newColumns)
    {
        parent::__construct($table);
        $this->newColumns = $newColumns;
    }

    /**
     * Return the new columns for the primary key.
     *
     * @return null|string|string[]
     */
    public function getNewColumns(): array|string|null
    {
        return $this->newColumns;
    }
}
