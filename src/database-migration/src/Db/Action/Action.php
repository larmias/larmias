<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Db\Action;

use Larmias\Database\Migration\Db\Table\Table;

abstract class Action
{
    protected Table $table;

    /**
     * Constructor.
     *
     * @param Table $table the Table to apply the action to
     */
    public function __construct(Table $table)
    {
        $this->table = $table;
    }

    /**
     * The table this action will be applied to.
     */
    public function getTable(): Table
    {
        return $this->table;
    }
}
